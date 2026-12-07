<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Settings {
	const OPTION = 'aligera_settings';

	public static function defaults() {
		return array(
			'level' => 'smart',
			'max_width' => 1920,
			'webp' => 0,
			'avif' => 0,
			'on_upload' => 0,
			'backup' => 1,
			'strip_exif' => 1,
			'thumbnails' => 1,
			'serve_nextgen' => 0,
			'excluded_sizes' => array(),
		);
	}

	public static function get() {
		$stored = get_option(self::OPTION, array());
		if (!is_array($stored)) {
			$stored = array();
		}
		$settings = array_merge(self::defaults(), $stored);
		if (!is_array($settings['excluded_sizes'])) {
			$settings['excluded_sizes'] = array();
		}
		return $settings;
	}

	public static function register() {
		register_setting('aligera', self::OPTION, array(
			'type' => 'array',
			'sanitize_callback' => array(__CLASS__, 'sanitize'),
			'default' => self::defaults(),
		));
	}

	public static function sanitize($input) {
		$output = self::defaults();
		if (!is_array($input)) {
			return $output;
		}
		$levels = array('smart', 'soft', 'strong', 'lossless');
		$level = isset($input['level']) ? (string) $input['level'] : 'smart';
		$output['level'] = in_array($level, $levels, true) ? $level : 'smart';
		$width = isset($input['max_width']) ? absint($input['max_width']) : 1920;
		if ($width !== 0 && $width < 320) {
			$width = 320;
		}
		if ($width > 8000) {
			$width = 8000;
		}
		$output['max_width'] = $width;
		foreach (array('webp', 'avif', 'on_upload', 'backup', 'strip_exif', 'thumbnails', 'serve_nextgen') as $key) {
			$output[$key] = empty($input[$key]) ? 0 : 1;
		}
		$output['excluded_sizes'] = array();
		if (!empty($input['excluded_sizes']) && is_array($input['excluded_sizes'])) {
			foreach ($input['excluded_sizes'] as $size) {
				$size = sanitize_key($size);
				if ($size !== '') {
					$output['excluded_sizes'][] = $size;
				}
			}
		}
		return $output;
	}
}
