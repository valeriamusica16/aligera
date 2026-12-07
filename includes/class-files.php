<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Files {
	public static function uploads_basedir() {
		$uploads = wp_upload_dir();
		return isset($uploads['basedir']) ? (string) $uploads['basedir'] : '';
	}

	public static function absolute($relative) {
		$relative = ltrim(wp_normalize_path((string) $relative), '/');
		return rtrim(self::uploads_basedir(), '/') . '/' . $relative;
	}

	public static function relative($absolute) {
		$base = rtrim(wp_normalize_path(self::uploads_basedir()), '/');
		$absolute = wp_normalize_path((string) $absolute);
		if ($base === '' || strpos($absolute, $base . '/') !== 0) {
			return '';
		}
		return ltrim(substr($absolute, strlen($base)), '/');
	}

	public static function protect($dir) {
		if (!wp_mkdir_p($dir)) {
			return;
		}
		$index = $dir . '/index.php';
		if (!file_exists($index)) {
			file_put_contents($index, "<?php\nexit;\n");
		}
		$rules = $dir . '/.htaccess';
		if (!file_exists($rules)) {
			file_put_contents($rules, "Options -Indexes\nRequire all denied\nDeny from all\n");
		}
	}

	public static function copy_file($from, $to) {
		if (!is_file($from)) {
			return false;
		}
		if (!wp_mkdir_p(dirname($to))) {
			return false;
		}
		return copy($from, $to);
	}

	public static function remove_tree($dir) {
		$dir = rtrim(wp_normalize_path((string) $dir), '/');
		$base = rtrim(wp_normalize_path(self::uploads_basedir()), '/');
		if ($base === '' || strpos($dir, $base . '/aligera-') !== 0) {
			return false;
		}
		if (!file_exists($dir)) {
			return true;
		}
		if (!is_dir($dir)) {
			return unlink($dir);
		}
		$items = scandir($dir);
		if (!is_array($items)) {
			return false;
		}
		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			self::remove_tree($dir . '/' . $item);
		}
		return rmdir($dir);
	}

	public static function attachment_paths($attachment_id) {
		$file = get_attached_file($attachment_id);
		$paths = array();
		if ($file && is_file($file)) {
			$paths[] = $file;
		}
		$meta = wp_get_attachment_metadata($attachment_id);
		$base = $file ? dirname($file) : '';
		if ($base && is_array($meta)) {
			if (!empty($meta['original_image'])) {
				$candidate = $base . '/' . $meta['original_image'];
				if (is_file($candidate)) {
					$paths[] = $candidate;
				}
			}
			if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
				foreach ($meta['sizes'] as $size) {
					if (empty($size['file'])) {
						continue;
					}
					$candidate = $base . '/' . $size['file'];
					if (is_file($candidate)) {
						$paths[] = $candidate;
					}
				}
			}
		}
		$all = array();
		foreach ($paths as $path) {
			$all[] = $path;
			foreach (array('webp', 'avif') as $extension) {
				$sibling = Aligera_Formats::sidecar_path($path, $extension);
				if ($sibling && is_file($sibling)) {
					$all[] = $sibling;
				}
			}
		}
		return array_values(array_unique($all));
	}

	public static function shared_block($attachment_id, $paths) {
		global $wpdb;
		foreach ($paths as $item) {
			$path = is_array($item) ? $item['path'] : $item;
			$relative = self::relative($path);
			if ($relative === '') {
				continue;
			}
			$wpdb->last_error = '';
			$others = $wpdb->get_col($wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id != %d",
				$relative,
				(int) $attachment_id
			));
			if (!empty($wpdb->last_error)) {
				return new WP_Error('aligera_shared', 'No se pudo comprobar si el archivo es compartido. No se ha modificado.');
			}
			if (is_array($others) && count($others) > 0) {
				return new WP_Error('aligera_shared', 'Ese archivo también pertenece a otra imagen de la biblioteca. No se ha modificado.');
			}
		}
		return true;
	}

	public static function other_claimants($attachment_id, $relative) {
		global $wpdb;
		$attachment_id = (int) $attachment_id;
		$relative = (string) $relative;
		$wpdb->last_error = '';
		$mains = $wpdb->get_col($wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id != %d",
			$relative,
			$attachment_id
		));
		if (!empty($wpdb->last_error) || !is_array($mains)) {
			return new WP_Error('aligera_restore', 'No se pudo comprobar si otra imagen usa esa ruta. No se ha restaurado nada.');
		}
		$ids = array();
		foreach ($mains as $id) {
			$ids[] = (int) $id;
		}
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND post_id != %d AND meta_value LIKE %s LIMIT 21",
			$attachment_id,
			'%' . $wpdb->esc_like($relative) . '%'
		), ARRAY_A);
		if (!empty($wpdb->last_error) || !is_array($rows)) {
			return new WP_Error('aligera_restore', 'No se pudo comprobar si otra imagen usa esa ruta. No se ha restaurado nada.');
		}
		if (count($rows) > 20) {
			return new WP_Error('aligera_restore', 'Hay demasiadas coincidencias de esa ruta. No se ha restaurado nada.');
		}
		foreach ($rows as $row) {
			$metadata = maybe_unserialize($row['meta_value']);
			if (self::metadata_claims(is_array($metadata) ? $metadata : array(), $relative)) {
				$ids[] = (int) $row['post_id'];
			}
		}
		return array_values(array_unique(array_filter($ids)));
	}

	public static function metadata_claims($metadata, $relative) {
		if (!is_array($metadata)) {
			return false;
		}
		$relative = ltrim(wp_normalize_path((string) $relative), '/');
		$file = isset($metadata['file']) ? ltrim(wp_normalize_path((string) $metadata['file']), '/') : '';
		if ($file !== '' && $file === $relative) {
			return true;
		}
		$dir = strpos($file, '/') !== false ? dirname($file) : '';
		if (!empty($metadata['original_image'])) {
			$original = $dir === '' ? (string) $metadata['original_image'] : $dir . '/' . $metadata['original_image'];
			if (ltrim(wp_normalize_path($original), '/') === $relative) {
				return true;
			}
		}
		if (empty($metadata['sizes']) || !is_array($metadata['sizes'])) {
			return false;
		}
		foreach ($metadata['sizes'] as $size) {
			if (empty($size['file'])) {
				continue;
			}
			$candidate = $dir === '' ? (string) $size['file'] : $dir . '/' . $size['file'];
			if (ltrim(wp_normalize_path($candidate), '/') === $relative) {
				return true;
			}
		}
		return false;
	}
}
