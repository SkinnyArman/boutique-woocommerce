const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { spawn } = require('child_process');
const { ROOT, php, phpJson, fixture, stockOf, login, fa, watchForErrors } = require('./helpers');

/**
 * Online payment (plugins/boutique-admin/inc/zarinpal.php). Zarinpal is scripted here: no network, no money.
 * A real run against their sandbox is done by hand before a release (see README).
 */
const ID = 'boutique_zarinpal';
// Earlier test files sell the same dress: start from a known number.
const setStock = (id, n) => php(`wc_update_product_stock(wc_get_product(${id}), ${n});`);

test.describe('زرین‌پال: منطق پول', () => {
  let c;
  test.beforeAll(() => {
    const code = fs.readFileSync(path.join(__dirname, 'fixtures/zarinpal-cases.php'), 'utf8').replace(/^<\?php/, '');
    const vid = fixture().vars['black|38'];
    const before = stockOf(vid);
    c = phpJson(`$VID = ${vid};\n${code}`);
    php(`wc_update_product_stock(wc_get_product(${vid}), ${before});`);
  });

  test('پرداخت عادی: مبلغ به ریال، تأیید سمت سرور، یک بار کم شدن موجودی، رفرش بی‌اثر', () => {
    const n = c.normal;
    expect(n.req.amount).toBe(n.total * 10);                    // toman -> rial
    expect(n.req.currency).toBe('IRR');
    expect(n.ver.amount).toBe(n.req.amount);
    expect(n.req.metadata.auto_verify).toBe(false);             // the bank returns money we never confirm
    expect(n.req.metadata.mobile).toBe('09120000000');          // typed with Persian digits
    expect(n.host).toContain('https://sandbox.zarinpal.com/');  // a local copy can't charge anyone
    expect(n).toMatchObject({ status: 'processing', ref: '111', r: ['paid', 'paid'], calls: ['verify'], stock: 4 });
    expect(c.fraction).toEqual({ rial: 12345680, usd: 0 });
  });

  test('هیچ راهی برای «پرداخت‌شده» کردن بدون تأیید زرین‌پال نیست', () => {
    expect(c.forged).toMatchObject({ r: 'unpaid', status: 'pending', paid: false, stock: 5 });
    expect(c.other_order).toMatchObject({ r: 'none', calls: [], status: 'pending', paid: false });
    for (const k of ['bad_merchant', 'no_ref', 'gateway_502']) expect(c[k], k).toMatchObject({ r: 'wait', status: 'pending', paid: false, open: '1' });
  });

  test('جواب گم شد یا مشتری برنگشت: کرون پیدایش می‌کند', () => {
    expect(c.lost_answer).toMatchObject({ r: 'wait', mid: 'pending', calls: ['verify'], status: 'processing', ref: '333' });
    expect(c.closed_tab).toMatchObject({ calls: ['inquiry', 'verify'], status: 'processing', ref: '444' });
    expect(c.hiccup).toMatchObject({ r: 'paid', calls: ['verify', 'verify'], status: 'processing', ref: '1717' });
    expect(c.day_later).toMatchObject({ status: 'pending', states: ['unknown'], open: '' });
  });

  test('سفارشی که نمی‌شود تحویل داد: پول گرفته نمی‌شود (verify صدا زده نمی‌شود)', () => {
    for (const k of ['price_changed', 'sold_at_till', 'cancelled_first', 'receipt_sent']) expect(c[k], k).toMatchObject({ r: 'refused', calls: [], paid: false });
    expect(c.sold_at_till).toMatchObject({ started: true, stock: 0 });
    expect(c.receipt_sent.method).toBe('bacs');
  });

  test('دو تب، دو پرداخت، عوض کردن روش پرداخت', () => {
    expect(c.two_tabs).toMatchObject({ started: true, r: ['paid', 'refused'], calls: ['verify'], ref: '1010', refund: null });
    expect(c.double_charge).toMatchObject({ status: 'processing', ref: '1110', stock: 4, refund: { 1111: { rial: 8000000 } } });
    expect(c.double_charge.refund[1110]).toBeUndefined();
    expect(c.died_halfway).toMatchObject({ r: 'paid', status: 'processing', ref: '1150', refund: null, states: ['paid'] });
    expect(c.twice_cancelled).toMatchObject({ status: 'cancelled', refund: { 1160: { rial: 8000000 }, 1161: { rial: 8000000 } } });
    expect(c.switched).toMatchObject({ r: 'paid', status: 'processing', method: ID, stock: [4, 4] });
    expect(c.pay_again_paid).toMatchObject({ done: true, calls: ['inquiry', 'verify'], ref: '1616' });
    expect(c.pay_again_unclear).toMatchObject({ error: true, calls: ['verify', 'verify'] });
  });

  test('لغو خودکار ووکامرس اول از بانک می‌پرسد', () => {
    expect(c.cancel_paid).toMatchObject({ cancel: false, status: 'processing', ref: '1414' });
    expect(c.cancel_offline.cancel).toBe(false);
    expect(c.cancel_at_bank.cancel).toBe(false);
    expect(c.cancel_left).toMatchObject({ cancel: true, states: ['dead'] });
  });

  test('پول رسید ولی سفارش لغو شده بود: منتظر تصمیم صاحب مغازه، و یادآور برگرداندن پول', () => {
    expect(c.cancelled_late.held).toMatchObject({ status: 'on-hold', paid: true, ref: '999' });
    expect(c.cancelled_late.held.odd).toContain('لغو');
    expect(c.cancelled_late.after).toMatchObject({ status: 'cancelled', refund: { 999: { rial: 8000000 } } });
  });

  test('لغو و برگرداندن پول: خودکار تا ۳۰ دقیقه، وگرنه یادآور؛ هیچ‌وقت دو بار', () => {
    const owes = (ref) => ({ [ref]: { rial: 8000000 } });
    expect(c.back_ok).toMatchObject({ r: 'done', calls: ['reverse'], same: true, status: 'refunded', refund: null, states: ['returned'], stock: 5 });
    expect(c.back_ok.total).toBeGreaterThan(0);
    expect(c.back_ok).toMatchObject({ refresh: 'paid', refresh_calls: [] });             // refreshing the old page takes nothing
    expect(c.back_late).toMatchObject({ can: false, r: 'manual', calls: [], status: 'cancelled', refund: owes(2102) });
    expect(c.back_ip).toMatchObject({ r: 'manual', waiting: false, status: 'cancelled', refund: owes(2103) });
    expect(c.back_ip.notes).toContain('آی‌پی سرور سایت');
    expect(c.back_lost).toMatchObject({ r: 'done', calls: ['reverse', 'inquiry'], status: 'refunded', refund: null });
    expect(c.back_cron).toMatchObject({ r: 'unclear', waiting: true, status: 'refunded', refund: null });
    expect(c.back_not).toMatchObject({ r: 'unclear', waiting: [true, false], status: 'cancelled', refund: owes(2106) });
    expect(c.back_twice).toMatchObject({ calls: [], refund: null, states: ['returned'] });
    expect(c.back_both).toMatchObject({ r: 'done', calls: ['reverse', 'reverse'], status: 'refunded', refund: null, states: ['returned', 'returned'] });
    expect(c.back_half).toMatchObject({ r: 'manual', status: 'cancelled', refund: owes(2110), states: ['paid', 'returned'] });
    expect(c.back_half.refund[2111]).toBeUndefined();
  });

  test('شروع پرداخت: سقف درگاه، قطعی، لباس نگه‌داشته‌شده برای دیگری، عوض شدن سبد', () => {
    expect(c.cap).toMatchObject({ error: true, calls: ['request'], status: 'pending' });
    expect(c.cap.notes).toContain('سقف تراکنش');
    expect(c.offline).toMatchObject({ error: true, calls: ['request', 'request'] });
    expect(c.held_by_other).toEqual({ error: true, calls: [] });
    expect(c.cart_changed).toEqual({ old: 'cancelled', started: true });
  });

  test('دو بازگشت هم‌زمان: فقط یک بار تأیید، یک بار کم شدن موجودی', async () => {
    const vid = fixture().vars['maroon|40'];
    const before = 3;
    setStock(vid, before);
    const auth = 'S' + String(Date.now()).padStart(35, '0');
    const id = Number(php(`$o = wc_create_order(['created_via' => 'checkout']); $o->add_product(wc_get_product(${vid}), 1);
      $o->set_payment_method('${ID}'); $o->calculate_totals(false); $o->save();
      boutique_zp_put($o, '${auth}', ['rial' => boutique_zp_rial($o)]); echo "\\n" . $o->get_id();`).split('\n').pop());
    const code = `<?php $n = 0; add_filter('pre_wp_mail', '__return_true');
      add_filter('pre_http_request', function ($p, $a, $u) use (&$n) { if (!str_contains($u, 'verify')) return new WP_Error('x', 'x'); $n++; sleep(2);
        return ['response' => ['code' => 200, 'message' => ''], 'headers' => [], 'cookies' => [], 'body' => '{"data":{"code":100,"ref_id":77},"errors":[]}']; }, 1, 3);
      $r = boutique_zp_settle(${id}, '${auth}'); echo "\\n" . json_encode([$r, $n]);`;
    const run = () => new Promise((ok, no) => {
      const p = spawn('docker', ['compose', '--profile', 'cli', 'run', '--rm', '-T', 'wpcli', 'eval-file', '-'], { cwd: ROOT, stdio: ['pipe', 'pipe', 'ignore'] });
      let out = ''; p.stdout.on('data', (d) => { out += d; }); p.on('error', no); p.on('close', () => ok(JSON.parse(out.trim().split('\n').pop())));
      p.stdin.end(code);
    });
    const [a, b] = await Promise.all([run(), run()]);
    expect([a[0], b[0]]).toEqual(['paid', 'paid']);
    expect(a[1] + b[1], 'verify فقط یک بار').toBe(1);
    expect(stockOf(vid)).toBe(before - 1);
    php(`wc_get_order(${id})->delete(true); wc_update_product_stock(wc_get_product(${vid}), ${before});`);
  });
});

test('زرین‌پال: صاحب مغازه همه حالت‌ها را در «امروز»، «سفارش‌ها» و «گزارش» درست می‌بیند', async ({ page }) => {
  const vid = fixture().vars['maroon|38'];
  setStock(vid, 9);
  const [paid, unpaid, gone, clash] = phpJson(`add_filter('pre_wp_mail', '__return_true'); $out = []; $n = 0;
    $mk = function ($name) use (&$out) { $o = wc_create_order(['created_via' => 'checkout']); $o->add_product(wc_get_product(${vid}), 1); $o->set_billing_first_name($name); $o->set_billing_phone('09120000000');
      $o->set_payment_method('${ID}'); $o->set_payment_method_title('پرداخت آنلاین'); $o->calculate_totals(false); $o->save(); $out[] = $o->get_id(); return $o; };
    $pay = function ($o, $ref) use (&$n) { $a = 'S' . str_pad((string) ++$n, 35, '0', STR_PAD_LEFT); boutique_zp_put($o, $a, ['rial' => boutique_zp_rial($o), 'asked' => time()]); boutique_zp_complete($o->get_id(), $a, $ref, ''); $o = wc_get_order($o->get_id()); boutique_zp_put($o, $a, ['paid_at' => time() - 3600]); };
    $o = $mk('الف'); $pay($o, '301'); $mk('ب'); $o = $mk('پ'); $o->update_status('cancelled'); $pay(wc_get_order($o->get_id()), '303');
    $o = $mk('ت'); $pay($o, '304'); $o = wc_get_order($o->get_id()); $o->update_meta_data('_boutique_zp_odd', 'لباس هم‌زمان در فروشگاه فروخته شد'); $o->save();
    echo "\\n" . json_encode($out);`);
  const status = (id) => php(`echo "\\n" . wc_get_order(${id})->get_status();`).split('\n').pop();
  const today = '/wp-admin/admin.php?page=boutique-today';
  const row = (sel, id) => page.locator(`section:has(${sel}) .b-order`, { has: page.locator(`input[name="order_id"][value="${id}"]`) });
  try {
    await login(page, 'manager');
    await page.goto(today);
    await expect(row('#b-ship', paid)).toContainText('آنلاین پرداخت شد ✓');
    // Problem orders are in one place only, with the right words and buttons.
    for (const id of [gone, clash]) {
      await expect(row('#b-odd', id)).toHaveCount(1);
      await expect(row('#b-confirm', id)).toHaveCount(0);
      await expect(row('#b-ship', id)).toHaveCount(0);
    }
    await expect(row('#b-odd', gone)).toContainText('لغو شده بود');

    await page.goto('/wp-admin/admin.php?page=boutique-orders');
    const card = (id) => page.locator('.b-orders .b-order', { hasText: `#${fa(id)}` });
    await expect(card(unpaid)).toContainText('آنلاین، پرداخت نشده');
    await expect(card(gone)).toContainText('پول رسیده، منتظر تصمیم شما');
    await page.goto('/wp-admin/admin.php?page=boutique-orders&tab=onhold');
    for (const id of [unpaid, gone]) await expect(card(id)).toHaveCount(0);

    // "I have it" sends it on; the other is cancelled, and so is a perfectly normal paid order.
    await page.goto(today);
    await row('#b-odd', gone).locator('button', { hasText: 'لباس را دارم' }).click();
    await expect(row('#b-ship', gone)).toHaveCount(1);
    expect(status(gone)).toBe('processing');
    let asked = '';
    page.on('dialog', (d) => { asked = d.message(); d.accept(); });
    await row('#b-odd', clash).locator('button', { hasText: 'لغو و برگرداندن پول' }).click();
    await expect(page.locator('#b-odd')).toHaveCount(0);
    expect(asked).toContain('باید خودتان این پول را از پنل زرین‌پال برگردانید');   // paid an hour ago
    await expect(page.locator('.b-notice')).toContainText('پول خودکار برنگشت');
    await row('#b-ship', paid).locator('button', { hasText: 'لغو و برگرداندن پول' }).click();
    for (const [id, ref] of [[clash, '304'], [paid, '301']]) await expect(row('#b-refund', id)).toContainText(ref);
    await page.goto('/wp-admin/admin.php?page=boutique-orders');
    await expect(card(paid)).toContainText('پول باید برگردد');
    await page.goto(today);
    await row('#b-refund', paid).locator('button').click();
    await expect(row('#b-refund', paid)).toHaveCount(0);
    expect(status(paid)).toBe('refunded');
    // A refund is a record of its own among the orders: every page must still open.
    for (const p of ['boutique-today', 'boutique-orders', 'boutique-orders&tab=done', 'boutique-reports']) {
      expect((await page.goto(`/wp-admin/admin.php?page=${p}`)).status(), p).toBe(200);
      await expect(page.locator('h1.b-title'), p).toBeVisible();
    }
    await page.goto(today);
    await expect(page.locator('#b-ship')).toBeVisible();
  } finally {
    php(`foreach ([${[paid, unpaid, gone, clash]}] as $i) { $o = wc_get_order($i); if ($o) $o->delete(true); }`);
  }
});

test.describe('زرین‌پال: مسیر مشتری', () => {
  const FAKE = "WPMU_PLUGIN_DIR . '/zz-fake-zarinpal.php'";
  let settings;

  test.beforeAll(() => {
    settings = php(`echo base64_encode(serialize(get_option('woocommerce_${ID}_settings', null)));`).split('\n').pop();
    // Zarinpal, as the web server sees it: every request opens, verify answers what the test asked for.
    php(`wp_mkdir_p(WPMU_PLUGIN_DIR);
      file_put_contents(${FAKE}, '<?php add_filter("pre_http_request", function ($p, $a, $u) {
        if (!preg_match("#zarinpal.com/pg/v4/payment/(\\\\w+)#", $u, $m)) return $p;
        $b = json_decode($a["body"], true);
        $say = "request" === $m[1] ? ["code" => 100, "authority" => "S" . str_pad((string) hrtime(true), 35, "0", STR_PAD_LEFT)]
          : ("inquiry" === $m[1] ? ["code" => 100, "status" => "IN_BANK"] : json_decode((string) get_option("zp_fake_verify"), true));
        if ("request" === $m[1]) update_option("zp_fake_request", $b, false);
        if (!$say) return new WP_Error("down", "down");
        return ["response" => ["code" => 200, "message" => ""], "headers" => [], "cookies" => [], "body" => json_encode(["data" => $say, "errors" => []])];
      }, 1, 3);
      add_filter("woocommerce_payment_successful_result", function ($r) {   // the bank page, without leaving the site
        $r["redirect"] = str_replace("https://sandbox.zarinpal.com", home_url("/robots.txt?bank="), $r["redirect"]); return $r; });');
      update_option('woocommerce_${ID}_settings', ['enabled' => 'yes', 'title' => 'پرداخت آنلاین', 'description' => 'با هر کارت بانکی، از درگاه امن زرین‌پال.', 'merchant_id' => '']);`);
  });
  test.afterAll(() => {
    php(`@unlink(${FAKE}); delete_option('zp_fake_verify'); delete_option('zp_fake_request');
      $s = unserialize(base64_decode('${settings}')); null === $s ? delete_option('woocommerce_${ID}_settings') : update_option('woocommerce_${ID}_settings', $s);`);
  });

  /** Order one dress and choose online payment; ends at (our stand-in for) the bank page. */
  async function toBank(page, variation) {
    const f = fixture();
    const [color, size] = variation.split('|');
    await page.goto(f.url, { waitUntil: 'networkidle' });
    await page.selectOption('select[name="attribute_pa_color"]', color);
    await page.selectOption('select[name="attribute_pa_size"]', size);
    await expect(page.locator('.single_add_to_cart_button')).not.toHaveClass(/disabled/);
    await Promise.all([page.waitForResponse((r) => r.request().method() === 'POST' && r.ok()), page.click('.single_add_to_cart_button')]);
    await page.waitForLoadState('networkidle');
    await page.goto('/checkout/', { waitUntil: 'networkidle' });
    for (const [k, v] of Object.entries({ first_name: 'مشتری', last_name: 'تست خودکار', address_1: 'خیابان آزمایش، پلاک ۱', postcode: '1234567890', phone: '09120000000' })) await page.fill(`#billing_${k}`, v);
    await page.waitForFunction(() => [...document.querySelector('#billing_city').options].some((o) => o.value));
    await page.evaluate(() => { const el = document.querySelector('#billing_city'); el.value = [...el.options].find((o) => o.value).value; window.jQuery(el).trigger('change'); });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('.blockUI')).toHaveCount(0);
    await expect(page.locator(`#payment_method_${ID}`)).toBeChecked();             // offered first, already selected
    await expect(page.locator('#place_order')).toHaveText('پرداخت');
    const mark = page.locator(`label[for="payment_method_${ID}"] img[alt="زرین‌پال"]`);
    await expect(mark).toBeVisible();
    expect(await mark.evaluate((i) => i.naturalWidth > 0 && new URL(i.src).origin === location.origin)).toBe(true);   // loaded, from our own site
    if (process.env.SHOT) for (const w of [1280, 390]) { await page.setViewportSize({ width: w, height: 900 }); await page.locator('#payment').screenshot({ path: `${process.env.SHOT}-${w}.png` }); }
    if (!(await page.isChecked('#terms'))) await page.check('#terms');
    await page.click('#place_order');
    await page.waitForURL(/bank=\/pg\/StartPay\/S/, { timeout: 30_000 });
    const auth = page.url().split('/').pop();
    const back = phpJson(`echo "\\n" . json_encode(get_option('zp_fake_request')['callback_url']);`);
    return { back: (status) => `${back}&Authority=${auth}&Status=${status}`, id: Number(back.match(/wc_order=(\d+)/)[1]) };
  }
  const say = (v) => php(`update_option('zp_fake_verify', '${v ? JSON.stringify(v) : ''}', false);`);
  const status = (id) => php(`echo "\\n" . wc_get_order(${id})->get_status();`).split('\n').pop();

  test('پشیمان می‌شود، دوباره پرداخت می‌کند، صفحه تشکر با کد پیگیری', async ({ page }) => {
    const vid = fixture().vars['black|38'];
    const before = 3;
    setStock(vid, before);
    const problems = watchForErrors(page);
    const bank = await toBank(page, 'black|38');
    expect(status(bank.id)).toBe('pending');

    // Presses "cancel" at the bank: back on a page where they can pay again, or choose card-to-card.
    await page.goto(bank.back('NOK'));
    await expect(page).toHaveURL(/order-pay/);
    await expect(page.locator('body')).toContainText('پرداخت انجام نشد');
    await expect(page.locator('#payment')).toContainText('کارت به کارت');
    expect(stockOf(vid)).toBe(before);

    // Typing Status=OK without paying changes nothing.
    say({ code: -51 });
    await page.goto(bank.back('OK'));
    await expect(page).toHaveURL(/order-pay/);
    expect(status(bank.id)).toBe('pending');

    // Pays this time.
    await page.click(`label[for="payment_method_${ID}"]`);
    if (await page.locator('#terms').count()) await page.check('#terms');
    await page.click('#place_order');
    await page.waitForURL(/StartPay/);
    const auth = page.url().split('/').pop();
    say({ code: 100, ref_id: 987654, card_pan: '502229******5995' });
    await page.goto(bank.back('OK').replace(/Authority=[^&]+/, `Authority=${auth}`));
    await expect(page).toHaveURL(/order-received/);
    await expect(page.locator('body')).toContainText('پرداخت انجام شد ✓');
    await expect(page.locator('body')).toContainText('987654');
    expect(status(bank.id)).toBe('processing');
    expect(stockOf(vid)).toBe(before - 1);
    await page.goto('/cart/');
    await expect(page.locator('.cart_item')).toHaveCount(0);
    expect(problems).toEqual([]);

    // The owner sees it ready to ship; cancelling it reminds her to return the money.
    await login(page, 'manager');
    await page.goto('/wp-admin/admin.php?page=boutique-today');
    await expect(page.locator('.b-panel', { hasText: 'آماده ارسال' }).or(page.locator('.b-panel', { hasText: 'تحویل حضوری' })).locator('.b-order', { hasText: 'آنلاین پرداخت شد ✓' }).first()).toBeVisible();
    php(`wc_get_order(${bank.id})->update_status('cancelled');`);
    await page.reload();
    const refund = page.locator('section', { has: page.locator('#b-refund') });
    await expect(refund).toContainText('987654');
    page.once('dialog', (d) => d.accept());
    await refund.locator('button', { hasText: 'پول را برگرداندم' }).first().click();
    await expect(page.locator('#b-refund')).toHaveCount(0);
    expect(status(bank.id)).toBe('refunded');
    php(`wc_get_order(${bank.id})->delete(true); wc_update_product_stock(wc_get_product(${vid}), ${before});`);
  });

  test('بانک جواب نمی‌دهد: «دوباره پرداخت نکنید»، بعد «بررسی دوباره» درستش می‌کند', async ({ page }) => {
    const vid = fixture().vars['maroon|38'];
    const before = 3;
    setStock(vid, before);
    const bank = await toBank(page, 'maroon|38');
    say(null);
    await page.goto(bank.back('OK'));
    await expect(page).toHaveURL(/order-received/);
    await expect(page.locator('body')).toContainText('لطفاً دوباره پرداخت نکنید');
    await expect(page.locator('body')).not.toContainText('پرداخت انجام شد ✓');
    expect(status(bank.id)).toBe('pending');
    say({ code: 101, ref_id: 5555 });
    await page.click('text=بررسی دوباره');
    await expect(page.locator('body')).toContainText('5555');
    expect(status(bank.id)).toBe('processing');
    php(`wc_get_order(${bank.id})->delete(true); wc_update_product_stock(wc_get_product(${vid}), ${before});`);
  });

  test('آدرس ساختگی: پیام روشن، بدون خطا', async ({ page }) => {
    await page.goto('/wc-api/boutique_zarinpal/?wc_order=1&Authority=S123&Status=OK');
    await expect(page).toHaveURL(/track/);
    await expect(page.locator('body')).toContainText('این پرداخت پیدا نشد');
  });
});
