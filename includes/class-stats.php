<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Stats {
	public static function format_bytes($bytes) {
		$bytes = (int) $bytes;
		if ($bytes < 1024) {
			return $bytes . ' B';
		}
		if ($bytes < 1048576) {
			return number_format_i18n($bytes / 1024, 1) . ' KB';
		}
		return number_format_i18n($bytes / 1048576, 2) . ' MB';
	}

	public static function percent($before, $after) {
		$before = (int) $before;
		$after = (int) $after;
		if ($before < 1 || $after >= $before) {
			return 0;
		}
		return (int) round((1 - ($after / $before)) * 100);
	}

	public static function mime_list() {
		return array('image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif');
	}

	public static function image_count() {
		global $wpdb;
		$placeholders = implode(',', array_fill(0, count(self::mime_list()), '%s'));
		$sql = "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit' AND post_mime_type IN ($placeholders)";
		return (int) $wpdb->get_var($wpdb->prepare($sql, ...self::mime_list()));
	}

	public static function totals() {
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT meta_key, SUM(CAST(meta_value AS UNSIGNED)) AS total
			FROM {$wpdb->postmeta}
			WHERE meta_key IN ('_aligera_before_main','_aligera_after_main','_aligera_before_all','_aligera_after_all')
			GROUP BY meta_key",
			ARRAY_A
		);
		$totals = array(
			'before_main' => 0,
			'after_main' => 0,
			'before_all' => 0,
			'after_all' => 0,
			'images' => 0,
		);
		if (!is_array($rows)) {
			return $totals;
		}
		$map = array(
			'_aligera_before_main' => 'before_main',
			'_aligera_after_main' => 'after_main',
			'_aligera_before_all' => 'before_all',
			'_aligera_after_all' => 'after_all',
		);
		foreach ($rows as $row) {
			if (isset($map[$row['meta_key']])) {
				$totals[$map[$row['meta_key']]] = (int) $row['total'];
			}
		}
		$totals['images'] = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_aligera_status' AND meta_value = 'optimized'"
		);
		return $totals;
	}

	public static function ids($force) {
		global $wpdb;
		$placeholders = implode(',', array_fill(0, count(self::mime_list()), '%s'));
		if ($force) {
			$sql = "SELECT ID FROM {$wpdb->posts}
				WHERE post_type = 'attachment' AND post_status = 'inherit' AND post_mime_type IN ($placeholders)
				ORDER BY ID ASC";
			return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, ...self::mime_list())));
		}
		$sql = "SELECT ID FROM {$wpdb->posts} p
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type IN ($placeholders)
			AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} m
				WHERE m.post_id = p.ID AND m.meta_key = '_aligera_status' AND m.meta_value IN ('optimized','skipped')
			)
			ORDER BY p.ID ASC";
		return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, ...self::mime_list())));
	}

	public static function pending_count() {
		return count(self::ids(false));
	}
}
