// Admin walk-through against a local test site with the playground certificate.
// Usage: PW=/path/to/node_modules/playwright WP=/path/to/wp node tests/shots.mjs <baseUrl> <outDir> <certDir>
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

const pw = (await import(process.env.PW + '/index.js')).default;
const [B, OUT, CERTS] = [process.argv[2].replace(/\/$/, ''), process.argv[3], process.argv[4]];
const wp = (...args) => execFileSync(process.env.WP, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const password = readFileSync(`${CERTS}/password_pokladni_cert_playground.txt`, 'utf8').trim();
const checks = [];
const check = (ok, name) => { checks.push([ok, name]); console.log((ok ? '  ok   ' : '  FAIL ') + name); };

const browser = await pw.chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: 2 });
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
const clean = () => page.addStyleTag({ content: '.update-nag, #wpfooter, .notice:not(.is-dismissible):not(.notice-error) { display: none !important; }' });
const shot = async (name) => { await clean(); await page.locator('#wpbody-content').screenshot({ path: `${OUT}/${name}.png` }); };
const phpErrors = async () => /Fatal error|Warning:|Notice:|Deprecated:/.test(await page.locator('#wpbody-content').innerText());

try {
	await page.goto(B + '/wp-login.php');
	await page.fill('#user_login', 'admin');
	await page.fill('#user_pass', 'admin');
	await page.click('#wp-submit');
	await page.waitForURL(/wp-admin/);

	// Empty state
	await page.goto(B + '/wp-admin/admin.php?page=eetsr&tab=settings');
	check(!(await phpErrors()), 'settings page renders without PHP errors');
	check(await page.locator('a.button.disabled', { hasText: 'Odeslat ověřovací zprávu' }).count() === 1, 'connection check is disabled before setup');
	check((await page.locator('#wpbody-content').innerText()).includes('Nastavení: hotovo 1 z 5'), 'setup checklist shows what is left');
	await shot('1-nastaveni-prazdne');

	// Wrong password
	await page.setInputFiles('input[name=eetsr_cert]', `${CERTS}/CA_EET-Playground-CZ00000019.p12`);
	await page.fill('input[name=eetsr_cert_password]', 'spatne');
	await page.click('#submit');
	await page.waitForLoadState('networkidle');
	check(await page.locator('.notice-error', { hasText: 'Heslo k souboru' }).count() === 1, 'wrong certificate password shows a clear message');

	// Fill everything
	await page.setInputFiles('input[name=eetsr_cert]', `${CERTS}/CA_EET-Playground-CZ00000019.p12`);
	await page.fill('input[name=eetsr_cert_password]', password);
	await page.check('input[name="eetsr[mode]"][value=live]');
	await page.fill('#eetsr_unit', '11');
	await page.fill('#eetsr_register', 'Výdejna č. 1');
	await page.check('input[name="eetsr[gateways][]"][value=cod]');
	await page.selectOption('#eetsr_status', 'completed');
	await page.check('input[name="eetsr[show_pok]"]');
	await page.fill('#eetsr_email', 'obchod@example.com');
	await page.fill('#eetsr_timeout', '15');
	await page.click('#submit');
	await page.waitForLoadState('networkidle');
	check(await page.locator('.notice-success', { hasText: 'certifikát nahrán' }).count() === 1, 'certificate upload is confirmed');
	check((await page.locator('#wpbody-content').innerText()).includes('CZ00000019'), 'certificate owner is shown');
	check(await page.inputValue('#eetsr_unit') === '11' && await page.inputValue('#eetsr_register') === 'Vydejna c. 1'
		&& await page.inputValue('#eetsr_email') === 'obchod@example.com' && await page.inputValue('#eetsr_timeout') === '15'
		&& await page.isChecked('input[name="eetsr[mode]"][value=live]') && await page.isChecked('input[name="eetsr[show_pok]"]')
		&& await page.inputValue('#eetsr_status') === 'completed', 'every field shows the saved value after reload');
	check(await page.inputValue('input[name=eetsr_cert_password]') === '', 'password field is empty after saving');
	await shot('2-nastaveni-vyplnene');

	// Connection check
	await page.click('a.button:has-text("Odeslat ověřovací zprávu")');
	await page.waitForLoadState('networkidle');
	check(await page.locator('.notice-success', { hasText: 'Spojení funguje' }).count() === 1, 'connection check succeeds against the playground');
	check(!(await page.locator('#wpbody-content').innerText()).includes('Nastavení: hotovo'), 'checklist disappears once everything is done');

	// Order: register through the status change
	const id = wp('eval', '$o=wc_create_order(); $p=wc_get_products(["limit"=>1])[0]; $o->add_product($p,2); $o->set_address(["first_name"=>"Jana","last_name"=>"Nováková","email"=>"kaspy.net+jana@gmail.com"],"billing"); $o->set_payment_method("cod"); $o->set_payment_method_title("Hotově při převzetí"); $o->set_currency("CZK"); $o->calculate_totals(); $o->set_status("processing"); $o->save(); echo $o->get_id();');
	const editUrl = wp('eval', `echo wc_get_order(${id})->get_edit_order_url();`);
	await page.goto(editUrl);
	check(await page.locator('#eetsr_order', { hasText: 'zaeviduje sama' }).count() === 1, 'order box announces automatic registration');
	await page.locator('#eetsr_order').screenshot({ path: `${OUT}/3-objednavka-pred.png` });
	wp('eval', `wc_get_order(${id})->update_status("completed");`);
	await page.goto(editUrl);
	const box = await page.locator('#eetsr_order').innerText();
	check(/Zaevidováno/.test(box) && /-ff/.test(box), 'order box shows the registered sale with its code');
	await page.locator('#eetsr_order').screenshot({ path: `${OUT}/4-objednavka-po.png` });

	// Manual registration of a bank-transfer order
	const id2 = wp('eval', '$o=wc_create_order(); $p=wc_get_products(["limit"=>1])[0]; $o->add_product($p,1); $o->set_payment_method("bacs"); $o->set_currency("CZK"); $o->calculate_totals(); $o->set_status("processing"); $o->save(); echo $o->get_id();');
	await page.goto(wp('eval', `echo wc_get_order(${id2})->get_edit_order_url();`));
	check(await page.locator('#eetsr_order', { hasText: 'Sama se nezaeviduje' }).count() === 1, 'order box explains why a transfer order is skipped');
	page.once('dialog', (d) => d.accept());
	await page.click('#eetsr_order a.button:has-text("Zaevidovat tržbu teď")');
	await page.waitForLoadState('networkidle');
	check(await page.locator('.notice-success', { hasText: 'odeslána a přijata' }).count() === 1 && /Zaevidováno/.test(await page.locator('#eetsr_order').innerText()), 'manual registration from the order works');

	// Refund + a waiting sale for the overview
	wp('eval', `wc_create_refund(["order_id"=>${id},"amount"=>100,"reason"=>"test"]);`);
	wp('eval', `add_filter("eetsr_endpoint",function(){return "https://127.0.0.1:9/";}); $o=wc_create_order(); $p=wc_get_products(["limit"=>1])[0]; $o->add_product($p,1); $o->set_payment_method("cod"); $o->set_currency("CZK"); $o->calculate_totals(); $o->save(); $o->update_status("completed"); global $wpdb; $wpdb->query("UPDATE {$wpdb->prefix}eetsr_sales SET sale_time=sale_time-7200 WHERE status='pending'");`);

	await page.goto(B + '/wp-admin/admin.php?page=eetsr');
	check(!(await phpErrors()), 'overview renders without PHP errors');
	const rows = await page.locator('table.wp-list-table tbody tr').count();
	check(rows === 4, `overview lists the four records (${rows})`);
	check(await page.locator('.notice-error', { hasText: 'nedorazila Finanční správě' }).count() === 1, 'late sale raises a warning');
	check(/Tento měsíc: zaevidovány 3 tržby/.test(await page.locator('#wpbody-content').innerText()), 'monthly summary counts the registered sales');
	await shot('5-prehled');
	await page.goto(B + '/wp-admin/admin.php?page=wc-orders');
	check(await page.locator('th.column-eetsr').first().innerText() === 'EET' && await page.locator('td.column-eetsr', { hasText: 'Čeká na odeslání' }).count() === 1
		&& await page.locator('td.column-eetsr', { hasText: 'Zaevidováno' }).count() === 2, 'orders list has an EET column with the state of each order');
	await shot('8-objednavky');
	await page.goto(B + '/wp-admin/admin.php?page=eetsr');
	await page.setViewportSize({ width: 390, height: 844 });
	await page.screenshot({ path: `${OUT}/6-prehled-mobil.png`, fullPage: true });
	await page.goto(B + '/wp-admin/admin.php?page=eetsr&tab=settings');
	await page.screenshot({ path: `${OUT}/7-nastaveni-mobil.png`, fullPage: true });
	await page.setViewportSize({ width: 1440, height: 1000 });

	// Send again
	await page.goto(B + '/wp-admin/admin.php?page=eetsr&status=pending');
	await page.click('a.button:has-text("Odeslat znovu")');
	await page.waitForLoadState('networkidle');
	check(await page.locator('.notice-success', { hasText: 'odeslána a přijata' }).count() === 1, '“Send again” delivers the waiting sale');
	check(await page.locator('.notice-error', { hasText: 'nedorazila' }).count() === 0, 'the warning disappears afterwards');

	// CSV
	const href = await page.locator('a.button:has-text("Export do CSV")').getAttribute('href');
	const csv = await (await ctx.request.get(href)).text();
	check(csv.startsWith('﻿') && csv.split('\n').filter(Boolean).length === 5 && csv.includes(';'), 'CSV export has a header and four rows');

	// Customer view
	const view = wp('eval', `echo wc_get_order(${id})->get_checkout_order_received_url();`);
	await page.goto(view);
	check(await page.locator('.eetsr-pok', { hasText: 'potvrzovací kód' }).count() === 1, 'customer sees the confirmation code when enabled');

	// Remove certificate
	await page.goto(B + '/wp-admin/admin.php?page=eetsr&tab=settings');
	page.once('dialog', (d) => d.accept());
	await page.click('a:has-text("Odebrat")');
	await page.waitForLoadState('networkidle');
	check(await page.locator('.notice-success', { hasText: 'odebrán' }).count() === 1 && await page.locator('.notice-error', { hasText: 'chybí certifikát' }).count() === 1, 'removing the certificate is confirmed and reported as a problem');
	check(errors.length === 0, 'no JavaScript errors' + (errors.length ? ': ' + errors[0] : ''));
} finally {
	await browser.close();
	wp('eval', 'global $wpdb; foreach($wpdb->get_col("SELECT DISTINCT order_id FROM {$wpdb->prefix}eetsr_sales") as $id){ $o=wc_get_order($id); if($o){ foreach($o->get_refunds() as $r){$r->delete(true);} $o->delete(true);} } $wpdb->query("TRUNCATE {$wpdb->prefix}eetsr_sales"); delete_option("eetsr_settings"); delete_option("eetsr_certificate"); delete_option("eetsr_last_test"); as_unschedule_all_actions("eetsr_retry",array(),"eetsr");');
}
const failed = checks.filter(([ok]) => !ok).length;
console.log(failed ? `\n${failed} FAILED` : `\nall ${checks.length} passed`);
process.exit(failed ? 1 : 0);
