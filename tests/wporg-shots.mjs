// Clean screenshots for the WordPress.org page (.wordpress-org/screenshot-N.png) with demo orders.
// Usage: PW=/path/to/node_modules/playwright WP=/path/to/wp node tests/wporg-shots.mjs <baseUrl> <outDir> <certDir>
// Runs against the playground; its markers (the "-ff" code ending and the playground notes) are
// replaced in the page before the shot so the pictures show what a live shop looks like.
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync, unlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';

const pw = (await import(process.env.PW + '/index.js')).default;
const [B, OUT, CERTS] = [process.argv[2].replace(/\/$/, ''), process.argv[3], process.argv[4]];
const wp = (...args) => execFileSync(process.env.WP, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const php = (code) => { const f = `${tmpdir()}/eetsr-seed-${Date.now()}.php`; writeFileSync(f, '<?php ' + code); try { return wp('eval-file', f); } finally { unlinkSync(f); } };

const seed = `
EETSR_Settings::store_certificate( file_get_contents( '${CERTS}/CA_EET-Playground-CZ00000019.p12' ), trim( file_get_contents( '${CERTS}/password_pokladni_cert_playground.txt' ) ) );
EETSR_Settings::save( array( 'mode' => 'live', 'unit' => '11', 'register' => 'eshop', 'gateways' => array( 'cod' ), 'shipping' => array( 'local_pickup' ), 'status' => 'completed', 'refunds' => 'yes', 'timeout' => 15, 'email' => 'obchod@example.com' ) );
update_option( 'eetsr_last_test', time(), false );
$people = array( array( 'Jana', 'Nováková', 2 ), array( 'Petr', 'Dvořák', 1 ), array( 'Lucie', 'Černá', 3 ), array( 'Tomáš', 'Král', 1 ), array( 'Eva', 'Malá', 2 ), array( 'Martin', 'Veselý', 1 ) );
$product = wc_get_products( array( 'limit' => 1 ) )[0];
$ids = array();
global $wpdb;
foreach ( $people as $i => $p ) {
	$o = wc_create_order();
	$o->add_product( $product, $p[2] );
	$o->set_address( array( 'first_name' => $p[0], 'last_name' => $p[1], 'email' => 'zakaznik' . $i . '@example.com' ), 'billing' );
	$s = new WC_Order_Item_Shipping(); $s->set_method_id( 'local_pickup' ); $s->set_method_title( 'Osobní odběr' ); $o->add_item( $s );
	$o->set_payment_method( 'cod' ); $o->set_payment_method_title( 'Hotově při převzetí' ); $o->set_currency( 'CZK' ); $o->calculate_totals(); $o->save();
	$o->update_status( 'completed' );
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET sale_time = %d WHERE order_id = %d', EETSR_Store::table(), time() - ( 5 - $i ) * 2100 - 600, $o->get_id() ) );
	$ids[] = $o->get_id();
}
wc_create_refund( array( 'order_id' => $ids[2], 'amount' => 300, 'reason' => 'Vrácené zboží' ) );
echo wp_json_encode( array( 'ids' => $ids, 'edit' => wc_get_order( $ids[0] )->get_edit_order_url() ) );`;
const cleanup = `global $wpdb; foreach ( $wpdb->get_col( 'SELECT DISTINCT order_id FROM ' . EETSR_Store::table() ) as $id ) { $o = wc_get_order( $id ); if ( $o ) { foreach ( $o->get_refunds() as $r ) { $r->delete( true ); } $o->delete( true ); } }
$wpdb->query( 'TRUNCATE ' . EETSR_Store::table() ); delete_option( 'eetsr_settings' ); delete_option( 'eetsr_certificate' ); delete_option( 'eetsr_last_test' );`;

const data = JSON.parse(php(seed).split('\n').pop());
const browser = await pw.chromium.launch();
try {
	const page = await (await browser.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 })).newPage();
	await page.goto(B + '/wp-login.php');
	await page.fill('#user_login', 'admin');
	await page.fill('#user_pass', 'admin');
	await page.click('#wp-submit');
	await page.waitForURL(/wp-admin/);
	const live = async () => {
		await page.addStyleTag({ content: '.update-nag, .notice, #wpfooter, #screen-meta-links { display: none !important; }' });
		await page.evaluate(() => {
			const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
			for (let n = w.nextNode(); n; n = w.nextNode()) {
				n.nodeValue = n.nodeValue.replace(/-ff\b/g, '-02').replace(/ \(testovací prostředí, neplatný\)/g, '')
					.replace('Používá se vývojářské testovací prostředí – potvrzovací kódy nejsou platné.', '');
			}
		});
	};
	await page.goto(B + '/wp-admin/admin.php?page=eetsr');
	await live();
	await page.locator('#wpbody-content').screenshot({ path: `${OUT}/screenshot-1.png` });

	await page.goto(B + '/wp-admin/admin.php?page=eetsr&tab=settings');
	await live();
	await page.locator('#wpbody-content').screenshot({ path: `${OUT}/screenshot-2.png` });

	await page.goto(data.edit);
	await live();
	await page.locator('#eetsr_order').screenshot({ path: `${OUT}/screenshot-3.png` });

	await page.goto(B + '/wp-admin/admin.php?page=wc-orders');
	await live();
	await page.addStyleTag({ content: '.column-wc_actions, [class*="column-packet"], .column-weight, .column-tracking { display: none !important; }' });
	const box = await page.locator('table.wp-list-table').boundingBox();
	await page.screenshot({ path: `${OUT}/screenshot-4.png`, clip: { x: box.x, y: box.y, width: Math.min(box.width, 1100), height: Math.min(box.height, 470) } });
	console.log('ok');
} finally {
	await browser.close();
	php(cleanup);
}
