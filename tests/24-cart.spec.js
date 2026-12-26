const { test, expect } = require('@playwright/test');
const { fixture, php, stockOf, toNumber, watchForErrors } = require('./helpers');

const PRICE = 800000;   // the fixture dress

test.describe.serial('سبد خرید: + و − خودش به‌روز می‌کند', () => {
  let before;
  test.beforeAll(() => { const id = fixture().vars['maroon|38']; before = stockOf(id); php(`wc_update_product_stock(${id}, 3);`); });
  test.afterAll(() => php(`wc_update_product_stock(${fixture().vars['maroon|38']}, ${before});`));

  for (const [name, viewport] of [['کامپیوتر', { width: 1280, height: 900 }], ['موبایل', { width: 390, height: 844 }]]) {
    test(name, async ({ page }) => {
      const problems = watchForErrors(page);
      await page.setViewportSize(viewport);
      const f = fixture();
      await page.goto(`/?add-to-cart=${f.id}&variation_id=${f.vars['maroon|38']}&attribute_pa_color=maroon&attribute_pa_size=38`);
      await page.goto('/cart/', { waitUntil: 'networkidle' });

      const qty = page.locator('.woocommerce-cart-form input.qty:visible');
      const plus = page.locator('.woocommerce-cart-form .ct-increase:visible');
      const minus = page.locator('.woocommerce-cart-form .ct-decrease:visible');
      const items = async () => toNumber(await page.locator('.cart_totals .cart-subtotal .amount').first().innerText());
      const settled = () => expect(page.locator('.blockUI')).toHaveCount(0);
      const total = (n) => expect.poll(items, { timeout: 15_000 }).toBe(n * PRICE);

      await total(1);
      await expect(page.locator('button[name="update_cart"]')).toBeHidden();
      await expect(page.locator('button[name="apply_coupon"]')).toBeVisible();
      if (process.env.SHOT) await page.screenshot({ path: `${process.env.SHOT}-${viewport.width}.png`, fullPage: true });

      await plus.click(); await total(2); await settled();
      await expect(qty).toHaveValue('2');
      await minus.click(); await total(1); await settled();

      // Two quick taps are one update.
      let posts = 0;
      const count = (r) => { if (r.method() === 'POST' && /\/cart\/?$/.test(new URL(r.url()).pathname)) posts++; };
      page.on('request', count);
      await plus.click(); await plus.click(); await total(3); await settled();
      page.off('request', count);
      expect(posts).toBe(1);

      // Never more than what is in stock.
      await plus.click(); await page.waitForTimeout(600); await settled();
      await expect(qty).toHaveValue('3');
      await total(3);

      // Typing works too (once you leave the box), and the server kept it.
      await qty.fill('2'); await qty.blur(); await total(2); await settled();
      await page.reload({ waitUntil: 'networkidle' });
      await expect(qty).toHaveValue('2');
      await total(2);

      // Down to nothing removes it.
      await minus.click(); await total(1); await settled();
      await minus.click();
      await expect(page.locator('.woocommerce-cart-form')).toHaveCount(0, { timeout: 15_000 });
      expect(problems).toEqual([]);
    });
  }
});
