<?php
/** Inert CMS HTML conversion. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;

/** Never evaluate Magento directives, PHP, WordPress shortcodes or blocks. */
final class Cms_Content {
	public static function sanitize( array $raw ) {
		$html = $raw['content'];
		$warnings = array();
		if ( preg_match( '/<\?(?:php|=)?|<script\b/i', $html ) ) {
			$warnings[] = __( 'Executable scripts or PHP were removed.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		if ( preg_match( '/<style\b|\sstyle\s*=/i', $html ) ) {
			$warnings[] = __( 'Source styles were removed; review the page appearance in your WordPress theme.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		$html = preg_replace( '/<\?[\s\S]*?(?:\?>|$)/', '', $html );
		$html = preg_replace( '#<(script|style|iframe|object|embed)\b[^>]*>[\s\S]*?(?:</\1\s*>|$)#i', '', $html );
		if ( preg_match( '/\{\{|data-content-type|data-pb-style/i', $html ) || ! empty( $raw['layout_update_xml'] ) || ! empty( $raw['custom_layout_update_xml'] ) ) {
			$warnings[] = __( 'Magento widgets, directives, Page Builder and layout features require manual review; they were not converted.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		$html = preg_replace( '/\{\{[\s\S]*?(?:\}\}|$)/', '', $html );
		if ( preg_match( '/\[[^\]]+\]|<!--\s*\/?wp:/i', $html ) ) {
			$warnings[] = __( 'WordPress shortcodes and block instructions were made inert.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		// Remove all comments, including malformed/unclosed block comments.
		$html = preg_replace( '/<!--[\s\S]*?(?:-->|$)/', '', $html );
		if ( preg_match( '/<(?:img|picture|source|video|audio)\b|(?:src|href)\s*=\s*["\']?(?:\/|\.\/|\.\.\/)/i', $html ) ) {
			$warnings[] = __( 'Images and media were not downloaded. Review media and relative links manually.', 'webkul-data-sync-for-magento-and-woocommerce' );
		}
		// Remote and relative media are omitted rather than loading broken or tracking assets.
		$html = preg_replace( '#<(?:img|source)\b[^>]*>|<(picture|video|audio)\b[^>]*>[\s\S]*?(?:</\1\s*>|$)#i', '', $html );
		$allowed = wp_kses_allowed_html( 'post' );
		unset( $allowed['img'], $allowed['iframe'], $allowed['script'], $allowed['style'], $allowed['audio'], $allowed['video'], $allowed['source'] );
		foreach ( $allowed as &$attributes ) {
			unset( $attributes['data-*'], $attributes['style'] );
		}
		unset( $attributes );
		$html = wp_kses( $html, $allowed );
		// Encode every bracket, including unknown future shortcode names. KSES precedes this
		// so its entity normalization cannot restore executable shortcode delimiters.
		$html = str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $html );
		return array( 'content' => $html, 'warnings' => array_values( array_unique( $warnings ) ) );
	}
}
