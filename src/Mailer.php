<?php

declare(strict_types=1);

namespace Tracksplash;

use RuntimeException;

/**
 * Zero-dependency transactional mailer supporting 'smtp', 'mail', and 'log' drivers.
 */
final class Mailer
{
    private string $driver;
    private string $fromAddress;
    private string $fromName;
    private string $logPath;
    /** @var array<string, mixed> */
    private array $smtp;

    /**
     * @param array<string, mixed> $mailConfig
     */
    public function __construct(array $mailConfig)
    {
        $driver = strtolower(trim((string) ($mailConfig['driver'] ?? 'log')));
        $this->driver = in_array($driver, ['smtp', 'mail', 'log'], true) ? $driver : 'log';
        $this->fromAddress = $this->sanitizeHeader((string) ($mailConfig['from_address'] ?? 'noreply@localhost'));
        $this->fromName = $this->sanitizeHeader((string) ($mailConfig['from_name'] ?? 'Tracksplash'));
        $this->logPath = (string) ($mailConfig['log_path'] ?? (__DIR__ . '/../logs/mail.log'));
        $this->smtp = is_array($mailConfig['smtp'] ?? null) ? $mailConfig['smtp'] : [];
    }

    /**
     * Sends a plain-text UTF-8 email using the configured driver.
     */
    public function send(string $toAddress, string $subject, string $body): void
    {
        $cleanTo = $this->sanitizeHeader($toAddress);
        $cleanSubject = $this->sanitizeHeader($subject);
        if ($cleanTo === '' || filter_var($cleanTo, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Invalid recipient email address.');
        }

        match ($this->driver) {
            'smtp' => $this->sendViaSmtp($cleanTo, $cleanSubject, $body),
            'mail' => $this->sendViaPhpMail($cleanTo, $cleanSubject, $body),
            default => $this->sendViaLog($cleanTo, $cleanSubject, $body),
        };
    }

    private function sendViaLog(string $toAddress, string $subject, string $body): void
    {
        $dir = dirname($this->logPath);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create mail log directory.');
        }

        $entry = sprintf(
            "[%s UTC] TO: %s | FROM: %s <%s> | SUBJECT: %s\n%s\n%s\n",
            gmdate('Y-m-d H:i:s'),
            $toAddress,
            $this->fromName,
            $this->fromAddress,
            $subject,
            $body,
            str_repeat('-', 60)
        );

        if (file_put_contents($this->logPath, $entry, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Failed to write email to log file.');
        }
    }

    private function sendViaPhpMail(string $toAddress, string $subject, string $body): void
    {
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . $this->formatAddressHeader($this->fromAddress, $this->fromName),
            'Reply-To: ' . $this->fromAddress,
        ];

        $additionalParams = filter_var($this->fromAddress, FILTER_VALIDATE_EMAIL) !== false
            ? '-f ' . escapeshellarg($this->fromAddress)
            : '';

        $ok = mail(
            $toAddress,
            $this->encodeSubject($subject),
            $body,
            implode("\r\n", $headers),
            $additionalParams
        );

        if (!$ok) {
            throw new RuntimeException('PHP mail() failed to accept message for delivery.');
        }
    }

    private function sendViaSmtp(string $toAddress, string $subject, string $body): void
    {
        $host = trim((string) ($this->smtp['host'] ?? ''));
        $port = (int) ($this->smtp['port'] ?? 465);
        $encryption = strtolower(trim((string) ($this->smtp['encryption'] ?? 'ssl')));
        $username = (string) ($this->smtp['username'] ?? '');
        $password = (string) ($this->smtp['password'] ?? '');

        if ($host === '' || $port <= 0) {
            throw new RuntimeException('SMTP host and port must be configured.');
        }

        $remote = $encryption === 'ssl' ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($remote, $errno, $errstr, 15);
        if ($socket === false) {
            throw new RuntimeException("SMTP connection failed: {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, 15);

        try {
            $this->expectSmtpCode($socket, [220]);

            $ehloHost = $this->sanitizeHeader((string) gethostname()) ?: 'localhost';
            $this->writeSmtpLine($socket, "EHLO {$ehloHost}");
            $this->expectSmtpCode($socket, [250]);

            if ($encryption === 'tls') {
                $this->writeSmtpLine($socket, 'STARTTLS');
                $this->expectSmtpCode($socket, [220]);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new RuntimeException('SMTP STARTTLS negotiation failed.');
                }
                $this->writeSmtpLine($socket, "EHLO {$ehloHost}");
                $this->expectSmtpCode($socket, [250]);
            }

            if ($username !== '') {
                $this->writeSmtpLine($socket, 'AUTH LOGIN');
                $this->expectSmtpCode($socket, [334]);
                $this->writeSmtpLine($socket, base64_encode($username));
                $this->expectSmtpCode($socket, [334]);
                $this->writeSmtpLine($socket, base64_encode($password));
                $this->expectSmtpCode($socket, [235]);
            }

            $this->writeSmtpLine($socket, "MAIL FROM:<{$this->fromAddress}>");
            $this->expectSmtpCode($socket, [250]);

            $this->writeSmtpLine($socket, "RCPT TO:<{$toAddress}>");
            $this->expectSmtpCode($socket, [250, 251]);

            $this->writeSmtpLine($socket, 'DATA');
            $this->expectSmtpCode($socket, [354]);

            $headers = [
                'Date: ' . gmdate('D, d M Y H:i:s +0000'),
                'From: ' . $this->formatAddressHeader($this->fromAddress, $this->fromName),
                'To: <' . $toAddress . '>',
                'Subject: ' . $this->encodeSubject($subject),
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
            ];

            $normalizedBody = str_replace(["\r\n", "\r"], "\n", $body);
            // Dot-stuff lines beginning with '.' per RFC 5321
            $dotStuffed = preg_replace('/^\./m', '..', $normalizedBody) ?? $normalizedBody;
            $payload = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $dotStuffed) . "\r\n.";

            $this->writeSmtpLine($socket, $payload);
            $this->expectSmtpCode($socket, [250]);

            $this->writeSmtpLine($socket, 'QUIT');
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     * @param array<int, int> $expectedCodes
     */
    private function expectSmtpCode($socket, array $expectedCodes): void
    {
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }

        if ($response === '') {
            throw new RuntimeException('Empty response from SMTP server.');
        }

        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new RuntimeException('Unexpected SMTP response: ' . trim($response));
        }
    }

    /**
     * @param resource $socket
     */
    private function writeSmtpLine($socket, string $line): void
    {
        if (fwrite($socket, $line . "\r\n") === false) {
            throw new RuntimeException('Failed to write to SMTP socket.');
        }
    }

    private function sanitizeHeader(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }

    private function formatAddressHeader(string $address, string $name): string
    {
        if ($name === '') {
            return "<{$address}>";
        }
        $safeName = str_replace('"', '\"', $name);
        return "\"{$safeName}\" <{$address}>";
    }

    private function encodeSubject(string $subject): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $subject) === 1) {
            return $subject;
        }
        return '=?UTF-8?B?' . base64_encode($subject) . '?=';
    }
}
