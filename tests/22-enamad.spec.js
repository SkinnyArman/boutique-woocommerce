const { test, expect } = require('@playwright/test');
const { php } = require('./helpers');

// eNamad's code exactly as eNamad issued it: it must not be edited.
const CODE = "<a referrerpolicy='origin' target='_blank' href='https://trustseal.enamad.ir/?id=9210836&Code=b1G7loQTlxlXrpXFBhBi6ZnHbcIxsk7J'><img referrerpolicy='origin' src='https://trustseal.enamad.ir/logo.aspx?id=9210836&Code=b1G7loQTlxlXrpXFBhBi6ZnHbcIxsk7J' alt='' style='cursor:pointer' code='b1G7loQTlxlXrpXFBhBi6ZnHbcIxsk7J'></a>";
const footerOn = (host) => php(`add_filter('home_url', fn() => '${host}'); ob_start(); do_action('blocksy:footer:before'); echo ob_get_clean();`);

test('اینماد: روی دامنه اصلی کد اینماد بدون هیچ تغییری بالای فوتر می‌آید', () => {
  for (const host of ['https://mezonaroosha.ir', 'https://www.mezonaroosha.ir']) {
    const html = footerOn(host);
    expect(html).toContain(CODE);
    expect(html).toContain('class="b-trust"');
  }
});

test('اینماد: روی کپی محلی/دامنه دیگر نشان داده نمی‌شود (درخواست بیرونی نمی‌سازد)', async ({ page }) => {
  expect(footerOn('http://localhost:8080')).not.toContain('enamad');
  await page.goto('/');
  await expect(page.locator('.b-trust')).toHaveCount(0);
  await expect(page.locator('footer, .ct-footer').first()).toBeVisible();
});
