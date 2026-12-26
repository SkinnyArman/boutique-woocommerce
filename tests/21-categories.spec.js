const { test, expect } = require('@playwright/test');
const { login, php, fixture, watchForErrors } = require('./helpers');

const NAME = 'دسته تست خودکار';
const cleanup = () => php(`$t = get_term_by('name', '${NAME}', 'product_cat'); if ($t) wp_delete_term($t->term_id, 'product_cat');`);

test.describe('«دسته‌بندی‌ها»', () => {
  test.beforeAll(cleanup);
  test.afterAll(cleanup);

  test('مدیر همه دسته‌ها را می‌بیند و دسته جدید اضافه می‌کند؛ فوراً در فرم لباس و منوی سایت می‌آید', async ({ page }) => {
    const problems = watchForErrors(page);
    await login(page, 'manager');
    await page.locator('#adminmenu a', { hasText: 'دسته‌بندی‌ها' }).first().click();
    await expect(page).toHaveURL(/page=boutique-categories/);
    await expect(page.locator('.b-catlist li', { hasText: 'پیراهن مجلسی' })).toBeVisible();
    await expect(page.locator('.b-catlist')).not.toContainText('حذف');      // no delete anywhere

    await page.fill('#b-cat-name', '  ' + NAME + ' ');
    await page.click('.b-cats__add button[type="submit"]');
    await expect(page.locator('.b-done')).toContainText(`دسته «${NAME}» اضافه شد`);
    await expect(page.locator('.b-catlist li.is-new')).toContainText(NAME);
    await expect(page.locator('.b-catlist li').last()).toContainText(NAME);   // goes to the end

    // Same name again: refused.
    await page.fill('#b-cat-name', NAME);
    await page.click('.b-cats__add button[type="submit"]');
    await expect(page.locator('.notice-error')).toContainText('از قبل هست');
    expect(Number(php(`echo count(get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'name' => '${NAME}']));`))).toBe(1);

    // In the product form…
    await page.goto('/wp-admin/admin.php?page=boutique-product');
    await expect(page.locator('label.b-chipcheck', { hasText: NAME })).toBeVisible();
    // …and in the site menu under «دسته‌بندی‌ها».
    await page.goto('/');
    await expect(page.locator('.b-menu-cats a', { hasText: NAME }).first()).toBeAttached();
    expect(problems).toEqual([]);
  });

  test('مدیر نمی‌تواند دسته را حذف کند؛ صفحه دسته‌های وردپرس او را به همین صفحه می‌برد', async ({ page }) => {
    const id = Number(php(`echo get_term_by('slug', 'evening', 'product_cat')->term_id;`));
    expect(php(`$u = get_user_by('login', 'manager'); echo user_can($u, 'delete_term', ${id}) ? 'yes' : 'no';`)).toBe('no');
    expect(php(`$u = get_user_by('login', 'admin'); echo user_can($u, 'delete_term', ${id}) ? 'yes' : 'no';`)).toBe('yes');
    await login(page, 'manager');
    await page.goto('/wp-admin/edit-tags.php?taxonomy=product_cat&post_type=product');
    await expect(page).toHaveURL(/page=boutique-categories/);
  });
});

test('شمارش و عکس دسته‌ها با هر تغییر لباس تازه می‌شود (فروش، پیش‌نویس، عوض شدن دسته، حذف)', async () => {
  // Each step is its own request, like real life: the remembered numbers must notice every change.
  const f = fixture();
  const cat = Number(php(`$t = wp_insert_term('دسته تست خودکار', 'product_cat', ['slug' => 'e2e-stats']); $id = is_wp_error($t) ? get_term_by('slug', 'e2e-stats', 'product_cat')->term_id : $t['term_id'];
    $p = wc_get_product(${f.id}); update_option('e2e_cats', $p->get_category_ids(), false); $p->set_category_ids([$id]); $p->save(); echo "\\n" . $id;`).split('\n').pop());
  const n = () => Number(php(`echo "\\n" . (boutique_category_stats()[${cat}]['n'] ?? 0);`).split('\n').pop());
  const stock = (q) => php(`foreach (wc_get_product(${f.id})->get_children() as $c) { wc_update_product_stock(wc_get_product($c), ${q}); }`);
  try {
    expect(n()).toBe(1);
    expect(php(`echo boutique_category_stats()[${cat}]['img'] === (int) wc_get_product(${f.id})->get_image_id() ? 'same' : 'other';`)).toContain('same');
    stock(0);
    expect(n(), 'فروخته شد').toBe(0);
    stock(2);
    expect(n(), 'دوباره موجود شد').toBe(1);
    php(`$p = wc_get_product(${f.id}); $p->set_status('draft'); $p->save();`);
    expect(n(), 'پیش‌نویس شد').toBe(0);
    php(`$p = wc_get_product(${f.id}); $p->set_status('publish'); $p->save();`);
    expect(n()).toBe(1);
    php(`wp_trash_post(${f.id});`);
    expect(n(), 'حذف شد').toBe(0);
    php(`wp_untrash_post(${f.id}); wp_publish_post(${f.id});`);
    expect(n()).toBe(1);
    php(`wp_set_object_terms(${f.id}, [], 'product_cat');`);
    expect(n(), 'از دسته بیرون رفت').toBe(0);
  } finally {
    php(`$p = wc_get_product(${f.id}); $p->set_status('publish'); $p->set_category_ids((array) get_option('e2e_cats')); $p->save(); delete_option('e2e_cats'); wp_delete_term(${cat}, 'product_cat');`);
    stock(3);
  }
});
