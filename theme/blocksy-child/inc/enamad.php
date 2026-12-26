<?php
/**
 * eNamad trust badge (نماد اعتماد الکترونیکی): the top tier of the footer on every page (the home page
 * included, as eNamad requires).
 *
 * The link and logo below are eNamad's own code, pasted unchanged: eNamad forbids editing it or using a copy of
 * the logo image. It loads from trustseal.enamad.ir, an Iranian government server that stays reachable
 * during international internet cutoffs (the one outside request the storefront makes). Only the wrapper
 * around it is ours: the seal sits in a white arch window (the site's one curve), on the footer's blush,
 * inside Blocksy's own .ct-container so its edges line up with the footer links below.
 *
 * Shown only on the domain the badge was issued for: anywhere else (local copies, tests) eNamad refuses it
 * and, from outside Iran, the image never loads.
 */
defined( 'ABSPATH' ) || exit;

const BOUTIQUE_ENAMAD_DOMAIN = 'mezonaroosha.ir';
const BOUTIQUE_ENAMAD_HTML   = "<a referrerpolicy='origin' target='_blank' href='https://trustseal.enamad.ir/?id=9210836&Code=b1G7loQTlxlXrpXFBhBi6ZnHbcIxsk7J'><img referrerpolicy='origin' src='https://trustseal.enamad.ir/logo.aspx?id=9210836&Code=b1G7loQTlxlXrpXFBhBi6ZnHbcIxsk7J' alt='' style='cursor:pointer' code='b1G7loQTlxlXrpXFBhBi6ZnHbcIxsk7J'></a>";

function boutique_enamad_enabled() {
	$on = BOUTIQUE_ENAMAD_DOMAIN === preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	return (bool) apply_filters( 'boutique_enamad_enabled', $on ); // a local preview can switch it on
}

add_action( 'blocksy:footer:before', function () {
	if ( ! boutique_enamad_enabled() ) { return; }
	?>
	<style>
	/* Same surface as the footer (Blocksy paints it with palette colour 6, remapped in dark mode), so the
	   trust tier and the links below read as one band. */
	.b-trust { background: var(--theme-palette-color-6, var(--b-blush)); }
	.b-trust { padding: 32px 0 0; }
	.b-trust__row { display: flex; align-items: flex-end; gap: 20px; padding-bottom: 26px; border-bottom: 1px solid var(--b-line); }
	/* The arch window: white on purpose in both themes, because the seal is drawn for a white ground. */
	.b-trust__arch { flex: none; display: grid; place-items: end center; width: 96px; height: 118px; padding-bottom: 10px; box-sizing: border-box;
		background: #fff; border: 1px solid var(--b-line); border-radius: 48px 48px var(--b-radius) var(--b-radius);
		transition: border-color .18s cubic-bezier(.16, 1, .3, 1); }
	.b-trust__arch a { display: block; line-height: 0; border-radius: var(--b-radius); }
	.b-trust__arch img { display: block; width: 72px; height: auto; }
	.b-trust__arch a:focus-visible { outline: 2px solid var(--b-rose-deep); outline-offset: 4px; }
	@media (hover: hover) and (pointer: fine) { .b-trust__arch:hover { border-color: var(--b-rose-deep); } }
	.b-trust__text { padding-bottom: 6px; max-width: 62ch; }
	.b-trust__title { margin: 0 0 4px; font-size: 1rem; font-weight: 800; color: var(--b-ink); line-height: 1.5; }
	.b-trust__note { margin: 0; font-size: .86rem; line-height: 1.8; color: var(--b-text); }
	@media (max-width: 689px) {
		.b-trust { padding-top: 26px; }
		.b-trust__row { gap: 16px; padding-bottom: 22px; }
		.b-trust__arch { width: 84px; height: 104px; padding-bottom: 9px; border-radius: 42px 42px var(--b-radius) var(--b-radius); }
		.b-trust__arch img { width: 62px; }
	}
	</style>
	<div class="b-trust" aria-label="نماد اعتماد الکترونیکی">
		<div class="ct-container">
			<div class="b-trust__row">
				<div class="b-trust__arch"><?php echo BOUTIQUE_ENAMAD_HTML; // eNamad's code, verbatim. ?></div>
				<div class="b-trust__text">
					<p class="b-trust__title">نماد اعتماد الکترونیکی</p>
					<p class="b-trust__note">مشخصات این فروشگاه نزد مرکز توسعه تجارت الکترونیکی ثبت شده است. برای دیدنش روی نماد بزنید.</p>
				</div>
			</div>
		</div>
	</div>
	<?php
} );
