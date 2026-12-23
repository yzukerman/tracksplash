#!/usr/bin/env python3
"""End-to-end headless Firefox Selenium regression suite against http://localhost:8080."""

from __future__ import annotations

import json
import os
import subprocess
import sys
import time
import urllib.parse
from selenium import webdriver
from selenium.webdriver.common.by import By
from selenium.webdriver.firefox.options import Options
from selenium.webdriver.support import expected_conditions as EC
from selenium.webdriver.support.ui import WebDriverWait

BASE_URL = os.environ.get("TRACKSPLASH_BASE_URL", "http://localhost:8080").rstrip("/")
CONTAINER = os.environ.get("TRACKSPLASH_WEB_CONTAINER", "tracksplash-web-1")

assertions = 0


def assert_true(cond: bool, msg: str) -> None:
    global assertions
    assertions += 1
    if not cond:
        raise AssertionError(f"Assertion failed: {msg}")


def run_php_in_container(php_code: str) -> str:
    proc = subprocess.run(
        ["docker", "exec", CONTAINER, "php", "-r", php_code],
        capture_output=True,
        text=True,
        check=True,
    )
    return proc.stdout.strip()


def seed_fixture_user() -> dict[str, object]:
    php = r"""
require '/var/www/html/src/Database.php';
$cfg = require '/var/www/html/config/config.php';
$pdo = (new Tracksplash\Database($cfg['db']))->getPdo();

$email = 'selenium-' . bin2hex(random_bytes(4)) . '@example.com';
$password = 'SeleniumPass123!';
$pdo->prepare('INSERT INTO users (email, password_hash, role, unsplash_username, is_active) VALUES (?, ?, "admin", "", 1)')
    ->execute([$email, password_hash($password, PASSWORD_BCRYPT)]);
$uid = (int) $pdo->lastInsertId();

$insPhoto = $pdo->prepare(
    'INSERT INTO photos (user_id, photo_id, slug, description, thumb_url, unsplash_url, uploaded_at, first_seen_at, is_active)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
);
$insStat = $pdo->prepare(
    'INSERT INTO photo_stats_daily
        (user_id, photo_id, stat_date, views_total, downloads_total, likes_total, views_delta, downloads_delta, collections_total, collections_delta)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);

$today = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$d35 = $today->modify('-34 days')->format('Y-m-d');
$d10 = $today->modify('-9 days')->format('Y-m-d');
$d0 = $today->format('Y-m-d');

// 35-day tracked older photo
$insPhoto->execute([
    $uid, 'sel_old_35d', 'sel-old-35d', 'Selenium Alpine Ridge',
    'https://images.unsplash.com/photo-1506744038136-46273834b3fb?w=400',
    'https://unsplash.com/photos/sel_old_35d',
    $today->modify('-400 days')->format('Y-m-d H:i:s'),
    $today->modify('-34 days')->format('Y-m-d H:i:s'),
]);
$insStat->execute([$uid, 'sel_old_35d', $d35, 1000, 50, 10, 0, 0, null, 0]);
$insStat->execute([$uid, 'sel_old_35d', $today->modify('-3 days')->format('Y-m-d'), 1200, 60, 12, 200, 10, null, 0]);
$insStat->execute([$uid, 'sel_old_35d', $d0, 1350, 68, 14, 150, 8, null, 0]);

// 10-day young photo
$insPhoto->execute([
    $uid, 'sel_young_10d', 'sel-young-10d', 'Selenium Young Mist',
    'https://images.unsplash.com/photo-1470071459604-3b5ec3a7fe05?w=400',
    'https://unsplash.com/photos/sel_young_10d',
    $today->modify('-9 days')->format('Y-m-d H:i:s'),
    $today->modify('-9 days')->format('Y-m-d H:i:s'),
]);
$insStat->execute([$uid, 'sel_young_10d', $d10, 100, 4, 2, 100, 4, null, 0]);
$insStat->execute([$uid, 'sel_young_10d', $d0, 220, 9, 4, 120, 5, null, 0]);

$pdo->prepare('INSERT INTO photo_tags (user_id, photo_id, tag_slug, tag_type, tag_title) VALUES (?, ?, ?, ?, ?)')
    ->execute([$uid, 'sel_old_35d', 'nature', 'topic', 'Nature']);
$pdo->prepare('INSERT INTO photo_tags (user_id, photo_id, tag_slug, tag_type, tag_title) VALUES (?, ?, ?, ?, ?)')
    ->execute([$uid, 'sel_old_35d', 'alpine', 'tag', 'alpine']);

$pdo->prepare(
    'INSERT INTO featured_topics (topic_slug, title, description, total_photos, unsplash_url, position, fetched_at)
     VALUES ("nature", "Nature", "Nature photography", 100000, "https://unsplash.com/t/nature", 0, ?)
     ON DUPLICATE KEY UPDATE title = VALUES(title), fetched_at = VALUES(fetched_at)'
)->execute([$today->format('Y-m-d H:i:s')]);

echo json_encode(['user_id' => $uid, 'email' => $email, 'password' => $password]);
"""
    return json.loads(run_php_in_container(php))


def cleanup_fixture_user(user_id: int) -> None:
    php = f"""
require '/var/www/html/src/Database.php';
$cfg = require '/var/www/html/config/config.php';
$pdo = (new Tracksplash\\Database($cfg['db']))->getPdo();
$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([{user_id}]);
"""
    run_php_in_container(php)


def main() -> int:
    fixture = seed_fixture_user()
    user_id = int(fixture["user_id"])
    email = str(fixture["email"])
    password = str(fixture["password"])

    options = Options()
    options.add_argument("-headless")
    driver = webdriver.Firefox(options=options)
    driver.set_window_size(1440, 900)
    wait = WebDriverWait(driver, 15)

    try:
        # 1. Login
        driver.get(f"{BASE_URL}/login")
        driver.find_element(By.NAME, "email").send_keys(email)
        driver.find_element(By.NAME, "password").send_keys(password)
        driver.find_element(By.CSS_SELECTOR, 'button[type="submit"]').click()
        wait.until(EC.presence_of_element_located((By.TAG_NAME, "table")))
        assert_true(urllib.parse.urlparse(driver.current_url).path == "/", "Login redirects to Dashboard /")

        # 2. Dashboard: Portfolio Trend chart, day click isolation, sticky table header & hidden null Collections column
        wait.until(EC.presence_of_element_located((By.ID, "portfolio-trend-canvas")))
        dash_canvas = driver.find_element(By.ID, "portfolio-trend-canvas")
        assert_true(dash_canvas.size["width"] > 100 and dash_canvas.size["height"] > 100, "Dashboard Portfolio Trend Chart.js canvas rendered")
        wait.until(lambda d: "→" in d.find_element(By.ID, "cmp-views-range").text)
        assert_true("→" in driver.find_element(By.ID, "cmp-downloads-range").text, "Dashboard range comparison shows Downloads start -> end")
        assert_true("→" in driver.find_element(By.ID, "cmp-likes-range").text, "Dashboard range comparison shows Likes start -> end")
        driver.find_element(By.CSS_SELECTOR, '[data-portfolio-mode="cumulative"]').click()
        # Verify single-day isolation via chart bar click
        wait.until(lambda d: d.execute_script("const c = Chart.getChart('portfolio-trend-canvas'); return c && c.data.labels.length > 0;"))
        driver.execute_script("""
            const c = Chart.getChart('portfolio-trend-canvas');
            const meta = c.getDatasetMeta(0);
            const pt = meta.data[0].getCenterPoint();
            c.options.onClick(null, [{ datasetIndex: 0, index: 0 }]);
        """)
        wait.until(EC.url_contains("start="))
        parsed_q = urllib.parse.parse_qs(urllib.parse.urlparse(driver.current_url).query)
        assert_true(parsed_q.get("start") == parsed_q.get("end") and len(parsed_q.get("start", [])) == 1, "Clicking chart day isolates single day (start == end)")
        assert_true("(1 day," in driver.find_element(By.TAG_NAME, "body").text, "Single-day isolation updates Dashboard header to 1 day")
        driver.get(f"{BASE_URL}/")
        wait.until(EC.presence_of_element_located((By.TAG_NAME, "table")))

        # Custom range visual calendar picker: greyed-out days without data vs enabled days with data
        driver.find_element(By.XPATH, "//button[contains(text(), 'Custom')]").click()
        wait.until(EC.visibility_of_element_located((By.ID, "custom-range-calendar")))
        disabled_cal_btns = driver.find_elements(By.CSS_SELECTOR, "#custom-range-calendar button[data-cal-date][disabled]")
        enabled_cal_btns = driver.find_elements(By.CSS_SELECTOR, "#custom-range-calendar button[data-cal-date]:not([disabled])")
        assert_true(len(disabled_cal_btns) > 0, "Calendar greys out/disables days without data")
        assert_true(len(enabled_cal_btns) >= 1, "Calendar enables days with data")
        first_enabled_date = enabled_cal_btns[0].get_attribute("data-cal-date")
        enabled_cal_btns[0].click()
        assert_true(driver.find_element(By.ID, "custom-range-start").get_attribute("value") == first_enabled_date, "Clicking calendar day updates start date input")
        driver.find_element(By.CSS_SELECTOR, '#custom-range-form button[type="submit"]').click()
        wait.until(EC.url_contains(f"start={first_enabled_date}"))
        assert_true(not driver.find_element(By.ID, "custom-range-form").is_displayed(), "Custom date range drawer hides after Apply Range")
        thead_pos = driver.execute_script(
            "const th = document.querySelector('table thead'); return th ? getComputedStyle(th).position : null;"
        )
        assert_true(thead_pos == "sticky", f"Dashboard thead position is sticky (got {thead_pos})")
        headers_text = [el.text.strip() for el in driver.find_elements(By.CSS_SELECTOR, "table thead th")]
        assert_true(all("COLLECTIONS" not in h.upper() for h in headers_text), "Dashboard hides Collections column when all values are null")

        # Switch to 7D preset so 10-day-old photo meets min_data_days=7, then filter age <= 30d
        driver.find_element(By.XPATH, "//a[normalize-space(text())='7D']").click()
        wait.until(EC.url_contains("preset=7"))
        driver.find_element(By.XPATH, "//a[contains(text(), '≤ 30d')]").click()
        wait.until(EC.url_contains("age=30"))
        rows = driver.find_elements(By.CSS_SELECTOR, "table tbody tr")
        assert_true(len(rows) == 1, f"age=30 with 7D preset shows 1 young photo (got {len(rows)})")

        # 3. Topics & Tags page
        driver.find_element(By.CSS_SELECTOR, 'header nav a[href="/topics"]').click()
        wait.until(EC.url_contains("/topics"))
        wait.until(EC.presence_of_element_located((By.TAG_NAME, "table")))
        topics_thead_pos = driver.execute_script(
            "const th = document.querySelector('table thead'); return th ? getComputedStyle(th).position : null;"
        )
        assert_true(topics_thead_pos == "sticky", f"Topics thead position is sticky (got {topics_thead_pos})")
        body_text = driver.find_element(By.TAG_NAME, "body").text
        assert_true("Nature" in body_text and "1 in portfolio" in body_text, "Featured Topics shows Nature with 1 in portfolio")

        # Drill down from alpine tag to Dashboard
        driver.find_element(By.XPATH, "//table//a[contains(@href, 'tag=alpine')]").click()
        wait.until(EC.url_contains("tag=alpine"))
        assert_true("Tag: alpine" in driver.find_element(By.TAG_NAME, "body").text, "Dashboard shows active Tag: alpine filter pill")

        # 4. Photo Detail layout, window gating & Chart.js rendering
        driver.get(f"{BASE_URL}/photo?id=sel_old_35d")
        wait.until(EC.presence_of_element_located((By.ID, "photo-trend-app")))
        perf_cards = driver.find_elements(By.CSS_SELECTOR, "#photo-trend-app .sm\\:grid-cols-4 > div")
        assert_true(len(perf_cards) == 4, f"Photo Detail has 4 Performance Trend cards (got {len(perf_cards)})")
        assert_true(len(driver.find_elements(By.ID, "collections-trend-section")) == 0, "Extra collections chart section is not present")

        btn_7d = driver.find_element(By.CSS_SELECTOR, '[data-trend-days="7"]')
        btn_30d = driver.find_element(By.CSS_SELECTOR, '[data-trend-days="30"]')
        btn_90d = driver.find_element(By.CSS_SELECTOR, '[data-trend-days="90"]')
        btn_all = driver.find_element(By.CSS_SELECTOR, '[data-trend-days="all"]')
        assert_true(btn_7d.is_enabled(), "7D button is enabled for 35d photo")
        assert_true(btn_30d.is_enabled(), "30D button is enabled for 35d photo")
        assert_true(not btn_90d.is_enabled(), "90D button is disabled for 35d photo")
        assert_true(btn_all.is_enabled(), "All Data Available button is enabled")

        # Click 7D and verify label + canvas
        btn_7d.click()
        wait.until(EC.text_to_be_present_in_element((By.ID, "metric-window-label"), "Last 7 Days"))
        canvas = driver.find_element(By.ID, "photo-trend-canvas")
        assert_true(canvas.size["width"] > 100 and canvas.size["height"] > 100, "Chart.js canvas rendered with non-zero dimensions")

        # Click All Data Available
        btn_all.click()
        wait.until(EC.text_to_be_present_in_element((By.ID, "metric-window-label"), "All Data Available"))

        # 4b. Portfolio-wide Performance (/portfolio)
        driver.get(f"{BASE_URL}/portfolio")
        wait.until(EC.presence_of_element_located((By.ID, "portfolio-trend-app")))
        p_canvas = driver.find_element(By.ID, "portfolio-trend-canvas")
        assert_true(p_canvas.size["width"] > 100 and p_canvas.size["height"] > 100, "Portfolio Chart.js canvas rendered")
        p_7d = driver.find_element(By.CSS_SELECTOR, '[data-portfolio-days="7"]')
        p_7d.click()
        wait.until(EC.text_to_be_present_in_element((By.ID, "portfolio-window-label"), "Last 7 Days"))
        driver.find_element(By.CSS_SELECTOR, '[data-portfolio-mode="cumulative"]').click()
        drivers_rows = driver.find_elements(By.CSS_SELECTOR, "#portfolio-drivers-tbody tr")
        assert_true(len(drivers_rows) == 2, f"Portfolio Top Drivers shows 2 photos (got {len(drivers_rows)})")

        # 5. Admin Sync Now on /sync-log (verifies redirect fix, no 500 error)
        driver.find_element(By.CSS_SELECTOR, 'header nav a[href="/sync-log"]').click()
        wait.until(EC.url_contains("/sync-log"))
        sync_btn = wait.until(EC.element_to_be_clickable((By.CSS_SELECTOR, 'form[action="/sync-log/run"] button[type="submit"]')))
        sync_btn.click()
        wait.until(EC.url_contains("/sync-log"))
        time.sleep(0.3)
        sync_body = driver.find_element(By.TAG_NAME, "body").text
        assert_true("Something went wrong" not in sync_body, "Sync Now does not trigger 500 Something went wrong")
        assert_true("No Unsplash username is configured" in sync_body, "Sync Now redirects cleanly and shows flash banner")

        print(f"PASS: All {assertions} Selenium browser regression assertions passed!")
        return 0
    finally:
        driver.quit()
        cleanup_fixture_user(user_id)


if __name__ == "__main__":
    sys.exit(main())
