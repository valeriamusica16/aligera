<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Formats {
	public static function strip_query($url) {
		$parts = explode('?', (string) $url, 2);
		$parts = explode('#', $parts[0], 2);
		return $parts[0];
	}

	public static function sidecar_path($path, $extension) {
		$extension = strtolower(ltrim((string) $extension, '.'));
		if ($extension === '') {
			return '';
		}
		$parts = explode('?', (string) $path, 2);
		$clean = $parts[0];
		$query = isset($parts[1]) ? '?' . $parts[1] : '';
		if (!preg_match('/\.(jpe?g|png|gif|webp|avif)$/i', $clean, $match)) {
			return '';
		}
		if (strcasecmp($match[1], $extension) === 0) {
			return '';
		}
		return $clean . '.' . $extension . $query;
	}

	public static function verified_copy($from, $to) {
		if (!is_file($from) || !is_readable($from)) {
			return false;
		}
		$dir = dirname($to);
		if (!is_dir($dir) || !is_writable($dir) || is_dir($to) || is_link($to)) {
			return false;
		}
		$hash = md5_file($from);
		$bytes = filesize($from);
		if (!is_string($hash) || $hash === '' || $bytes === false || !copy($from, $to)) {
			return false;
		}
		clearstatcache(true, $to);
		if (!is_file($to) || filesize($to) !== $bytes || !hash_equals($hash, (string) md5_file($to))) {
			if (is_file($to)) {
				unlink($to);
			}
			return false;
		}
		return $hash;
	}

	public static function replace_extension($path, $extension) {
		$extension = strtolower(ltrim((string) $extension, '.'));
		if ($extension === '') {
			return '';
		}
		$parts = explode('?', (string) $path, 2);
		$clean = $parts[0];
		$query = isset($parts[1]) ? '?' . $parts[1] : '';
		$replaced = preg_replace('/\.(jpe?g|png|gif|webp|avif)$/i', '.' . $extension, $clean, 1);
		if (!is_string($replaced) || strcasecmp($replaced, $clean) === 0) {
			return '';
		}
		return $replaced . $query;
	}

	public static function upload_relative($url) {
		$url = html_entity_decode((string) $url, ENT_QUOTES, 'UTF-8');
		$url = self::strip_query($url);
		$path = parse_url($url, PHP_URL_PATH);
		if (!is_string($path) || $path === '') {
			$path = $url;
		}
		$marker = '/wp-content/uploads/';
		$position = strpos($path, $marker);
		if ($position === false) {
			return '';
		}
		$relative = rawurldecode(substr($path, $position + strlen($marker)));
		$relative = ltrim(str_replace('\\', '/', $relative), '/');
		if ($relative === '' || strpos($relative, '..') !== false) {
			return '';
		}
		return $relative;
	}

	public static function map_srcset($srcset, $extension, $resolver) {
		$out = array();
		foreach (explode(',', (string) $srcset) as $part) {
			$part = trim($part);
			if ($part === '' || !preg_match('/^(\S+)(.*)$/', $part, $matches)) {
				continue;
			}
			$sibling = call_user_func($resolver, html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), $extension);
			if (!is_string($sibling) || $sibling === '') {
				continue;
			}
			$out[] = $sibling . $matches[2];
		}
		return implode(', ', $out);
	}

	public static function extract_attachment_ids($text) {
		$ids = array();
		$text = (string) $text;
		if (preg_match_all('/wp-image-(\d+)/', $text, $matches)) {
			foreach ($matches[1] as $id) {
				$ids[(int) $id] = true;
			}
		}
		if (preg_match_all('/wp-att-(\d+)/', $text, $matches)) {
			foreach ($matches[1] as $id) {
				$ids[(int) $id] = true;
			}
		}
		if (preg_match_all('/wp:image\s+\{[^}]*"id"\s*:\s*(\d+)/', $text, $matches)) {
			foreach ($matches[1] as $id) {
				$ids[(int) $id] = true;
			}
		}
		if (preg_match_all('/"ids"\s*:\s*\[([0-9,\s]+)\]/', $text, $matches)) {
			foreach ($matches[1] as $list) {
				foreach (preg_split('/\s*,\s*/', trim($list)) as $id) {
					if ($id !== '') {
						$ids[(int) $id] = true;
					}
				}
			}
		}
		if (preg_match_all('/attachment_id";i:(\d+)/', $text, $matches)) {
			foreach ($matches[1] as $id) {
				$ids[(int) $id] = true;
			}
		}
		if (preg_match_all('/\[gallery\b[^\]]*ids\s*=\s*["\']([0-9,\s]+)["\']/i', $text, $matches)) {
			foreach ($matches[1] as $list) {
				foreach (preg_split('/\s*,\s*/', trim($list)) as $id) {
					if ($id !== '') {
						$ids[(int) $id] = true;
					}
				}
			}
		}
		if (preg_match_all('/"id"\s*:\s*(\d+)/', $text, $matches)) {
			foreach ($matches[1] as $id) {
				$ids[(int) $id] = true;
			}
		}
		if (preg_match_all('/(?:thumbnail_id|image_id|image-id|featured_media)";i:(\d+)/', $text, $matches)) {
			foreach ($matches[1] as $id) {
				$ids[(int) $id] = true;
			}
		}
		if (preg_match_all('/(?<!\d)i:(\d+);/', $text, $matches)) {
			foreach ($matches[1] as $id) {
				$ids[(int) $id] = true;
			}
		}
		unset($ids[0]);
		return $ids;
	}

	public static function extract_upload_paths($text) {
		$text = str_replace('\\/', '/', (string) $text);
		$found = array();
		if (!preg_match_all('~/wp-content/uploads/([^"\'?\s>#]+?\.(?:jpe?g|png|gif|webp|avif))~i', $text, $matches)) {
			return $found;
		}
		foreach ($matches[1] as $path) {
			$path = rawurldecode($path);
			$path = rtrim($path, '.,);');
			if ($path !== '' && strpos($path, '..') === false) {
				$found[$path] = true;
			}
		}
		return $found;
	}
}
