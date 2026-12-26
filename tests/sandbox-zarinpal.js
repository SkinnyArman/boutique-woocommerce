/**
 * Pays two orders through Zarinpal's real test server (fake money, needs internet):
 *   node tests/sandbox-zarinpal.js [folder for screenshots]
 * 1. a normal payment; 2. the customer pays and closes the tab, and only the 5-minute job can find it.
 * Then the owner cancels each one and the money goes back ("reverse").
 */
const { chromium } = require('@playwright/test');
const cfg = require('./playwright.config.js');
const { wpcli, php, phpJson } = require('./helpers');

const KEY = 'woocommerce_boutique_zarinpal_settings';
const last = (s) => s.split('\n').pop();
const shots = process.argv[2];

(async () => {
  const fixture = JSON.parse(wpcli(['eval-file', '/scripts/test-fixture.php', 'create']).split('\n').filter((l) => l.startsWith('{')).pop());
  const saved = last(php(`echo base64_encode(serialize(get_option('${KEY}', null)));`));
  php(`update_option('${KEY}', ['enabled' => 'yes', 'title' => 'پرداخت آنلاین', 'description' => 'با هر کارت بانکی، از درگاه امن زرین‌پال.', 'merchant_id' => '']);`);
  const browser = await chromium.launch({ executablePath: cfg.use.launchOptions.executablePath });
  const orders = [];
  let failed = false;

  const pay = async (closeTab) => {
    const [id, url] = phpJson(`$o = wc_create_order(['created_via' => 'checkout']); $o->add_product(wc_get_product(${fixture.vars['black|38']}), 1);
      $o->set_billing_first_name('تست'); $o->set_billing_phone('09120000000'); $o->set_payment_method('boutique_zarinpal'); $o->calculate_totals(false); $o->save();
      echo "\\n" . json_encode([$o->get_id(), $o->get_checkout_payment_url()]);`);
    orders.push(id);
    const page = await browser.newPage({ viewport: { width: 390, height: 844 }, locale: 'fa-IR', deviceScaleFactor: 2 });
    const shot = (n) => shots && page.screenshot({ path: `${shots}/zp-${n}.png`, fullPage: n !== 'bank' });
    await page.goto(url, { waitUntil: 'networkidle' });
    await shot('pay');
    if (await page.locator('#terms').count()) await page.check('#terms');
    await page.click('#place_order');
    await page.waitForURL(/sandbox\.zarinpal\.com/, { timeout: 40_000 });
    await shot('bank');
    if (closeTab) await page.route(/localhost/, (r) => r.abort());
    await page.locator('a[href*="status=OK"]').first().click();
    if (closeTab) {
      await page.waitForTimeout(3000);
      php(`$o = wc_get_order(${id}); foreach (boutique_zp_attempts($o) as $a => $x) boutique_zp_put($o, $a, ['at' => time() - 300]); do_action('boutique_zp_cron');`);
    } else {
      await page.waitForURL(/order-received/, { timeout: 40_000 });
      await page.waitForLoadState('networkidle');
      await shot('thanks');
    }
    await page.close();
    const o = phpJson(`$o = wc_get_order(${id}); echo "\\n" . json_encode(['status' => $o->get_status(), 'ref' => $o->get_transaction_id(), 'toman' => (float) $o->get_total(), 'attempts' => array_values(boutique_zp_attempts($o))]);`);
    const ok = o.status === 'processing' && o.ref && o.attempts[0].rial === o.toman * 10;
    failed ||= !ok;
    const back = phpJson(`$r = boutique_zp_cancel_and_return(wc_get_order(${id}), 'لغو'); $o = boutique_zp_fresh(${id}); [ $c, $d ] = boutique_zp_call('inquiry', ['authority' => array_key_first(boutique_zp_attempts($o))]);
      echo "\\n" . json_encode(['result' => $r, 'status' => $o->get_status(), 'zarinpal' => $d['status'] ?? $c]);`);
    failed ||= back.result !== 'done';
    console.log(back.result === 'done' ? '✓' : '✘', 'money back:', JSON.stringify(back));
    console.log(ok ? '✓' : '✘', closeTab ? 'paid, then closed the tab:' : 'normal payment:', JSON.stringify(o));
  };

  try { await pay(false); await pay(true); } catch (e) { failed = true; console.error(e.message.split('\n')[0]); }
  await browser.close();
  php(`foreach ([${orders}] as $id) { wc_get_order($id)->delete(true); } $s = unserialize(base64_decode('${saved}')); null === $s ? delete_option('${KEY}') : update_option('${KEY}', $s);`);
  wpcli(['eval-file', '/scripts/test-fixture.php', 'delete']);
  process.exit(failed ? 1 : 0);
})();
