<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Locks {
	private static $held = array();
	private static $tickets = array();

	public static function acquire($attachment_id, $paths = array()) {
		$base = realpath(Aligera_Files::uploads_basedir());
		if ($base === false || !is_dir($base)) {
			return new WP_Error('aligera_lock', 'No se pudo comprobar la carpeta de imágenes. No se ha modificado la foto.');
		}
		$base = rtrim(wp_normalize_path($base), '/');
		$resources = array();
		if ((int) $attachment_id > 0) {
			$resources['attachment:' . (int) $attachment_id] = true;
		}
		foreach ((array) $paths as $item) {
			$path = is_array($item) && isset($item['path']) ? $item['path'] : $item;
			if (!is_string($path) || $path === '') {
				return new WP_Error('aligera_lock', 'Hay una ruta de imagen incompleta. No se ha modificado la foto.');
			}
			$family = array($path);
			foreach (array('webp', 'avif') as $extension) {
				$sibling = Aligera_Formats::sidecar_path($path, $extension);
				if ($sibling !== '') {
					$family[] = $sibling;
				}
			}
			foreach ($family as $candidate) {
				$canonical = self::canonical($candidate);
				if ($canonical === '' || strpos($canonical, $base . '/') !== 0) {
					return new WP_Error('aligera_lock', 'Una ruta no pertenece a la carpeta de imágenes de este sitio. No se ha modificado la foto.');
				}
				$resources['file:' . $canonical] = true;
				if (is_file($candidate)) {
					$stat = @stat($candidate);
					if (is_array($stat) && !empty($stat['ino'])) {
						$resources['inode:' . $stat['dev'] . ':' . $stat['ino']] = true;
					}
				}
			}
		}
		if (!$resources) {
			return new WP_Error('aligera_lock', 'Falta la imagen que se quiere bloquear.');
		}
		$root = Aligera_Backup::root() . '/locks';
		Aligera_Files::protect(Aligera_Backup::root());
		if (is_link($root) || (!is_dir($root) && !wp_mkdir_p($root))) {
			return new WP_Error('aligera_lock', 'No se pudo preparar el bloqueo de imágenes. No se ha modificado la foto.');
		}
		$real_root = realpath($root);
		if ($real_root === false || strpos(wp_normalize_path($real_root), $base . '/') !== 0) {
			return new WP_Error('aligera_lock', 'La carpeta de bloqueo no pertenece a este sitio. No se ha modificado la foto.');
		}
		$keys = array_keys($resources);
		sort($keys, SORT_STRING);
		$acquired = array();
		foreach ($keys as $resource) {
			$key = $base . '|' . $resource;
			if (isset(self::$held[$key])) {
				self::$held[$key]['depth']++;
				$acquired[] = $key;
				continue;
			}
			$file = $root . '/' . hash('sha256', $resource) . '.lock';
			if (is_link($file)) {
				self::release_keys($acquired);
				return new WP_Error('aligera_lock', 'No se pudo comprobar el bloqueo de esa imagen. No se ha modificado.');
			}
			$handle = @fopen($file, 'c+');
			if (!$handle || !@flock($handle, LOCK_EX | LOCK_NB)) {
				if (is_resource($handle)) {
					fclose($handle);
				}
				self::release_keys($acquired);
				return new WP_Error('aligera_busy', 'Otra operación está trabajando con esta foto o con uno de sus archivos. Espera y vuelve a intentarlo.');
			}
			self::$held[$key] = array('handle' => $handle, 'depth' => 1);
			$acquired[] = $key;
		}
		$token = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(16));
		self::$tickets[$token] = $acquired;
		return array('token' => $token);
	}

	public static function release($ticket) {
		if (!is_array($ticket) || empty($ticket['token']) || !isset(self::$tickets[$ticket['token']])) {
			return;
		}
		$keys = self::$tickets[$ticket['token']];
		unset(self::$tickets[$ticket['token']]);
		self::release_keys($keys);
	}

	private static function release_keys($keys) {
		foreach (array_reverse($keys) as $key) {
			if (!isset(self::$held[$key])) {
				continue;
			}
			self::$held[$key]['depth']--;
			if (self::$held[$key]['depth'] <= 0) {
				flock(self::$held[$key]['handle'], LOCK_UN);
				fclose(self::$held[$key]['handle']);
				unset(self::$held[$key]);
			}
		}
	}

	private static function canonical($path) {
		$resolved = realpath($path);
		if ($resolved !== false) {
			return wp_normalize_path($resolved);
		}
		$tail = array(basename($path));
		$parent = dirname($path);
		while (!is_dir($parent) && $parent !== dirname($parent)) {
			array_unshift($tail, basename($parent));
			$parent = dirname($parent);
		}
		$resolved = realpath($parent);
		if ($resolved === false || in_array('..', $tail, true) || in_array('.', $tail, true)) {
			return '';
		}
		return rtrim(wp_normalize_path($resolved), '/') . '/' . implode('/', $tail);
	}
}
