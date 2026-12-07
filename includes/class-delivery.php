<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Delivery {
	public static function hooks() {
		add_filter('wp_content_img_tag', array(__CLASS__, 'filter_img_tag'), 20, 3);
		add_filter('wp_get_attachment_image', array(__CLASS__, 'filter_attachment_image'), 20, 2);
		add_filter('the_content', array(__CLASS__, 'filter_content'), 99);
		add_filter('widget_block_content', array(__CLASS__, 'filter_content'), 99);
		add_filter('widget_text_content', array(__CLASS__, 'filter_content'), 99);
		add_action('wp_enqueue_scripts', array(__CLASS__, 'assets'));
	}

	public static function assets() {
		if (!self::active()) {
			return;
		}
		wp_enqueue_style('aligera-front', ALIGERA_URL . 'public/front.css', array(), ALIGERA_VERSION);
	}

	public static function filter_img_tag($html, $context = '', $attachment_id = 0) {
		unset($context, $attachment_id);
		return self::wrap_tag($html);
	}

	public static function filter_attachment_image($html, $attachment_id = 0) {
		unset($attachment_id);
		return self::wrap_tag($html);
	}

	public static function filter_content($html) {
		if (!self::active() || !is_string($html) || strpos($html, '<img') === false) {
			return $html;
		}
		$replaced = preg_replace_callback('/<img\b[^>]*>/i', array(__CLASS__, 'match_tag'), $html);
		return is_string($replaced) ? $replaced : $html;
	}

	public static function match_tag($matches) {
		return self::wrap_tag($matches[0]);
	}

	public static function sibling_url($url, $extension) {
		$url = html_entity_decode((string) $url, ENT_QUOTES, 'UTF-8');
		$relative = Aligera_Formats::upload_relative($url);
		if ($relative === '') {
			return '';
		}
		$sibling_relative = Aligera_Formats::sidecar_path($relative, $extension);
		if ($sibling_relative === '') {
			return '';
		}
		if (!is_file(Aligera_Files::absolute($sibling_relative))) {
			return '';
		}
		return Aligera_Formats::sidecar_path(Aligera_Formats::strip_query($url), $extension);
	}

	private static function active() {
		if (is_admin()) {
			return false;
		}
		$settings = Aligera_Settings::get();
		return !empty($settings['serve_nextgen']);
	}

	private static function wrap_tag($html) {
		if (!self::active() || !is_string($html) || $html === '') {
			return $html;
		}
		if (stripos($html, 'data-aligera=') !== false) {
			return $html;
		}
		if (!preg_match('/\bsrc\s*=\s*("|\')([^"\']+)\1/i', $html, $src_match)) {
			return $html;
		}
		$src = html_entity_decode($src_match[2], ENT_QUOTES, 'UTF-8');
		if (Aligera_Formats::upload_relative($src) === '') {
			return $html;
		}
		$path = parse_url(Aligera_Formats::strip_query($src), PHP_URL_PATH);
		$extension = strtolower(pathinfo(is_string($path) ? $path : '', PATHINFO_EXTENSION));
		$sources = '';
		foreach (array('avif', 'webp') as $format) {
			if ($format === $extension) {
				continue;
			}
			$srcset = '';
			if (preg_match('/\bsrcset\s*=\s*("|\')([^"\']+)\1/i', $html, $set_match)) {
				$srcset = Aligera_Formats::map_srcset($set_match[2], $format, array(__CLASS__, 'sibling_url'));
			}
			if ($srcset === '') {
				$single = self::sibling_url($src, $format);
				if ($single === '') {
					continue;
				}
				$srcset = $single;
			}
			$sizes = '';
			if (preg_match('/\bsizes\s*=\s*("|\')([^"\']+)\1/i', $html, $sizes_match)) {
				$sizes = ' sizes=' . $sizes_match[1] . esc_attr($sizes_match[2]) . $sizes_match[1];
			}
			$sources .= '<source type="image/' . $format . '" srcset="' . esc_attr($srcset) . '"' . $sizes . '>';
		}
		if ($sources === '') {
			return $html;
		}
		$marked = preg_replace('/<img\b/i', '<img data-aligera="1"', $html, 1);
		return '<picture class="aligera">' . $sources . $marked . '</picture>';
	}
}
