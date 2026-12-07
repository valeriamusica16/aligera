<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Optimizer {
	private static $running = false;

	public static function hooks() {
		add_filter('wp_generate_attachment_metadata', array(__CLASS__, 'on_generate'), 20, 2);
		add_filter('big_image_size_threshold', array(__CLASS__, 'threshold'));
	}

	public static function threshold($default) {
		$settings = Aligera_Settings::get();
		if (empty($settings['on_upload'])) {
			return $default;
		}
		$max = (int) $settings['max_width'];
		if ($max === 0) {
			return false;
		}
		if ($max < 320) {
			return $default;
		}
		return $max;
	}

	public static function on_generate($metadata, $attachment_id) {
		if (self::$running) {
			return $metadata;
		}
		$settings = Aligera_Settings::get();
		if (empty($settings['on_upload'])) {
			return $metadata;
		}
		if (!Aligera_Engine::is_supported_mime((string) get_post_mime_type($attachment_id))) {
			return $metadata;
		}
		self::$running = true;
		$result = self::optimize($attachment_id, is_array($metadata) ? $metadata : array(), false, false);
		self::$running = false;
		if (is_wp_error($result)) {
			return $metadata;
		}
		if (!empty($result['metadata']) && is_array($result['metadata'])) {
			return $result['metadata'];
		}
		return $metadata;
	}

	public static function optimize($attachment_id, $metadata = null, $force = false, $persist = true) {
		$attachment_id = (int) $attachment_id;
		@set_time_limit(180);
		if ($attachment_id <= 0 || get_post_type($attachment_id) !== 'attachment') {
			return new WP_Error('aligera_id', 'Imagen no válida.');
		}
		$mime = (string) get_post_mime_type($attachment_id);
		if (!Aligera_Engine::is_supported_mime($mime)) {
			return new WP_Error('aligera_mime', 'Este formato no se optimiza.');
		}
		$settings = Aligera_Settings::get();
		$file = get_attached_file($attachment_id);
		if (!is_array($metadata)) {
			$metadata = wp_get_attachment_metadata($attachment_id);
		}
		if (!is_array($metadata)) {
			$metadata = array();
		}
		$lock_paths = array();
		if ($file && is_file($file)) {
			$lock_paths = self::paths($file, $metadata, $settings);
		} elseif ($force && Aligera_Backup::has_backup($attachment_id)) {
			$saved = get_post_meta($attachment_id, '_aligera_backup', true);
			if (is_array($saved)) {
				foreach ($saved as $item) {
					if (!empty($item['source'])) {
						$lock_paths[] = Aligera_Files::absolute($item['source']);
					}
				}
			}
		}
		if (!$lock_paths) {
			return new WP_Error('aligera_file', 'No se encontró el archivo.');
		}
		$lock = Aligera_Locks::acquire($attachment_id, $lock_paths);
		if (is_wp_error($lock)) {
			return $lock;
		}
		try {
			if ($force && Aligera_Backup::has_backup($attachment_id)) {
				$restored = Aligera_Backup::restore_files($attachment_id);
				if (is_wp_error($restored)) {
					return $restored;
				}
				$metadata = wp_get_attachment_metadata($attachment_id);
				if (!is_array($metadata)) {
					$metadata = array();
				}
				$file = get_attached_file($attachment_id);
			}
			$status = (string) get_post_meta($attachment_id, '_aligera_status', true);
			if (!$force && ($status === 'optimized' || $status === 'skipped')) {
				return self::payload($attachment_id, $metadata, $status);
			}
			if (!$file || !is_file($file)) {
				return new WP_Error('aligera_file', 'No se encontró el archivo.');
			}
			if ($mime === 'image/gif' && Aligera_Engine::gif_is_animated($file)) {
				update_post_meta($attachment_id, '_aligera_status', 'skipped');
				update_post_meta($attachment_id, '_aligera_note', 'GIF animado');
				return self::payload($attachment_id, $metadata, 'skipped');
			}
			$paths = self::paths($file, $metadata, $settings);
			$shared = Aligera_Files::shared_block($attachment_id, $paths);
			if (is_wp_error($shared)) {
				return $shared;
			}
			$ensured = Aligera_Backup::ensure($attachment_id, array_column($paths, 'path'));
			if (is_wp_error($ensured)) {
				return $ensured;
			}
			$owned = self::owned_sidecars($attachment_id);
			$registry = get_post_meta($attachment_id, '_aligera_sidecars', true);
			if (!is_array($registry)) {
				$registry = array();
			}
			$before_main = 0;
			$after_main = 0;
			$before_all = 0;
			$after_all = 0;
			$notes = array();
			foreach ($paths as $item) {
				$result = Aligera_Engine::process($item['path'], array(
					'level' => $settings['level'],
					'max_width' => (int) $settings['max_width'],
					'resize' => $item['resize'],
					'strip_exif' => !empty($settings['strip_exif']),
					'webp' => !empty($settings['webp']),
					'avif' => !empty($settings['avif']),
					'owned_sidecars' => $owned,
				));
				if (!empty($result['created_sidecars']) && is_array($result['created_sidecars'])) {
					foreach ($result['created_sidecars'] as $created) {
						$relative = Aligera_Files::relative($created);
						if ($relative !== '' && is_file($created)) {
							$registry[$relative] = md5_file($created);
							$owned[] = $created;
						}
					}
				}
				if (!empty($result['error'])) {
					if ($item['role'] === 'main') {
						$restored = Aligera_Backup::restore_files($attachment_id);
						update_post_meta($attachment_id, '_aligera_status', 'error');
						$note = $result['error'];
						if (is_wp_error($restored)) {
							$note .= ' ' . $restored->get_error_message();
						}
						update_post_meta($attachment_id, '_aligera_note', $note);
						return new WP_Error('aligera_engine', $note);
					}
					$notes[] = basename($item['path']);
					continue;
				}
				if (!empty($result['skipped']) && $item['role'] === 'main') {
					update_post_meta($attachment_id, '_aligera_status', 'skipped');
					update_post_meta($attachment_id, '_aligera_note', $result['note']);
					return self::payload($attachment_id, $metadata, 'skipped');
				}
				$served = self::served($result);
				if ($item['role'] === 'main') {
					$before_main = (int) $result['bytes_before'];
					$after_main = $served;
					if (!empty($result['width']) && !empty($result['height'])) {
						$metadata['width'] = (int) $result['width'];
						$metadata['height'] = (int) $result['height'];
					}
					$metadata['filesize'] = (int) $result['bytes_after'];
					$before_all += (int) $result['bytes_before'];
					$after_all += $served;
				} elseif ($item['role'] === 'size') {
					$before_all += (int) $result['bytes_before'];
					$after_all += $served;
					if (isset($metadata['sizes'][$item['size']])) {
						$metadata['sizes'][$item['size']]['filesize'] = (int) $result['bytes_after'];
						if (!empty($result['resized']) && !empty($result['width'])) {
							$metadata['sizes'][$item['size']]['width'] = (int) $result['width'];
							$metadata['sizes'][$item['size']]['height'] = (int) $result['height'];
						}
					}
				}
			}
			update_post_meta($attachment_id, '_aligera_status', 'optimized');
			update_post_meta($attachment_id, '_aligera_before_main', $before_main);
			update_post_meta($attachment_id, '_aligera_after_main', $after_main);
			update_post_meta($attachment_id, '_aligera_before_all', $before_all);
			update_post_meta($attachment_id, '_aligera_after_all', $after_all);
			if ($notes) {
				update_post_meta($attachment_id, '_aligera_note', 'Algunas miniaturas no se pudieron optimizar.');
			} else {
				delete_post_meta($attachment_id, '_aligera_note');
			}
			if ($registry) {
				update_post_meta($attachment_id, '_aligera_sidecars', $registry);
			}
			if ($persist) {
				wp_update_attachment_metadata($attachment_id, $metadata);
			}
			return self::payload($attachment_id, $metadata, 'optimized', $before_main, $after_main);
		} finally {
			Aligera_Locks::release($lock);
		}
	}

	private static function paths($file, $metadata, $settings) {
		$paths = array(array(
			'path' => $file,
			'role' => 'main',
			'resize' => true,
			'size' => '',
		));
		$base = dirname($file);
		if (!empty($metadata['original_image'])) {
			$original = $base . '/' . $metadata['original_image'];
			if (is_file($original) && $original !== $file) {
				$paths[] = array(
					'path' => $original,
					'role' => 'original',
					'resize' => true,
					'size' => '',
				);
			}
		}
		if (!empty($settings['thumbnails']) && !empty($metadata['sizes']) && is_array($metadata['sizes'])) {
			$max = (int) $settings['max_width'];
			foreach ($metadata['sizes'] as $name => $size) {
				if (in_array($name, $settings['excluded_sizes'], true) || empty($size['file'])) {
					continue;
				}
				$path = $base . '/' . $size['file'];
				if (!is_file($path) || $path === $file) {
					continue;
				}
				$resize = $max >= 320 && !empty($size['width']) && (int) $size['width'] > $max;
				$paths[] = array(
					'path' => $path,
					'role' => 'size',
					'resize' => $resize,
					'size' => $name,
				);
			}
		}
		return $paths;
	}

	private static function owned_sidecars($attachment_id) {
		$registry = get_post_meta($attachment_id, '_aligera_sidecars', true);
		$owned = array();
		if (!is_array($registry)) {
			return $owned;
		}
		foreach ($registry as $relative => $hash) {
			if (!is_string($relative) || !is_string($hash) || $hash === '') {
				continue;
			}
			$absolute = Aligera_Files::absolute($relative);
			if (is_file($absolute) && hash_equals($hash, (string) md5_file($absolute))) {
				$owned[] = $absolute;
			}
		}
		return $owned;
	}

	private static function served($result) {
		$served = (int) $result['bytes_after'];
		if ($served < 1) {
			$served = (int) $result['bytes_before'];
		}
		foreach (array('avif_bytes', 'webp_bytes') as $key) {
			$value = isset($result[$key]) ? (int) $result[$key] : 0;
			if ($value > 0 && $value < $served) {
				$served = $value;
			}
		}
		return $served;
	}

	private static function payload($attachment_id, $metadata, $status, $before = null, $after = null) {
		if ($before === null) {
			$before = (int) get_post_meta($attachment_id, '_aligera_before_main', true);
		}
		if ($after === null) {
			$after = (int) get_post_meta($attachment_id, '_aligera_after_main', true);
		}
		return array(
			'metadata' => is_array($metadata) ? $metadata : array(),
			'status' => $status,
			'id' => (int) $attachment_id,
			'title' => get_the_title($attachment_id),
			'before' => (int) $before,
			'after' => (int) $after,
			'percent' => Aligera_Stats::percent($before, $after),
			'note' => (string) get_post_meta($attachment_id, '_aligera_note', true),
		);
	}
}
