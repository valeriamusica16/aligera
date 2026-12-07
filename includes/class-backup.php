<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Backup {
	public static function root() {
		return Aligera_Files::absolute('aligera-backup');
	}

	public static function ensure($attachment_id, $paths) {
		$settings = Aligera_Settings::get();
		if (empty($settings['backup'])) {
			return new WP_Error('aligera_backup', 'Activa la copia original en Ajustes antes de optimizar. No se ha modificado la foto.');
		}
		$existing = get_post_meta($attachment_id, '_aligera_backup', true);
		if (is_array($existing) && $existing) {
			$valid = self::verify_record($existing);
			if (is_wp_error($valid)) {
				return $valid;
			}
			return self::append_missing($attachment_id, $paths, $existing);
		}
		$dir_relative = 'aligera-backup/' . (int) $attachment_id;
		Aligera_Files::protect(self::root());
		if (!wp_mkdir_p(Aligera_Files::absolute($dir_relative))) {
			return new WP_Error('aligera_backup', 'No se pudo crear la carpeta de copias. No se ha modificado la foto.');
		}
		$saved = array();
		$used_names = array();
		$created = array();
		foreach ($paths as $path) {
			if (!is_file($path)) {
				continue;
			}
			$relative = Aligera_Files::relative($path);
			if ($relative === '') {
				self::rollback($created);
				return new WP_Error('aligera_backup', 'Hay un archivo fuera de la carpeta de subidas. No se ha modificado la foto.');
			}
			$name = basename($path);
			if (isset($used_names[$name])) {
				$name = substr(md5($relative), 0, 8) . '-' . $name;
			}
			$used_names[$name] = true;
			$backup_relative = $dir_relative . '/' . $name;
			$destination = Aligera_Files::absolute($backup_relative);
			$hash = Aligera_Formats::verified_copy($path, $destination);
			if ($hash === false) {
				self::rollback($created);
				return new WP_Error('aligera_backup', 'Falló la copia de ' . basename($path) . '. No se ha modificado la foto.');
			}
			$created[] = $destination;
			$saved[] = array(
				'source' => $relative,
				'backup' => $backup_relative,
				'hash' => $hash,
				'bytes' => (int) filesize($path),
			);
		}
		if (!$saved) {
			self::rollback($created);
			return new WP_Error('aligera_backup', 'No había archivos que copiar. No se ha modificado la foto.');
		}
		update_post_meta($attachment_id, '_aligera_backup', $saved);
		$saved_check = get_post_meta($attachment_id, '_aligera_backup', true);
		$valid = self::verify_record($saved_check);
		if (is_wp_error($valid)) {
			delete_post_meta($attachment_id, '_aligera_backup');
			self::rollback($created);
			return $valid;
		}
		return true;
	}

	public static function restore_files($attachment_id) {
		$saved = get_post_meta($attachment_id, '_aligera_backup', true);
		$valid = self::verify_record($saved);
		if (is_wp_error($valid)) {
			return $valid;
		}
		$paths = array();
		foreach ($saved as $item) {
			$paths[] = Aligera_Files::absolute($item['source']);
		}
		$lock = Aligera_Locks::acquire($attachment_id, $paths);
		if (is_wp_error($lock)) {
			return $lock;
		}
		try {
			$blocked = self::restore_blocked($attachment_id, $saved);
			if (is_wp_error($blocked)) {
				return $blocked;
			}
			foreach ($saved as $item) {
				$source = Aligera_Files::absolute($item['source']);
				$backup = Aligera_Files::absolute($item['backup']);
				if (!wp_mkdir_p(dirname($source))) {
					return new WP_Error('aligera_restore', 'No se pudo preparar la carpeta de la foto. La copia original se conserva.');
				}
				$hash = Aligera_Formats::verified_copy($backup, $source);
				if ($hash === false || !hash_equals($item['hash'], $hash)) {
					return new WP_Error('aligera_restore', 'No se pudo restaurar ' . basename($item['source']) . '. La copia original se conserva.');
				}
			}
			self::refresh_metadata($attachment_id);
			$sidecars = self::remove_registered_sidecars($attachment_id);
			self::clear_status($attachment_id);
			if (is_wp_error($sidecars)) {
				update_post_meta($attachment_id, '_aligera_note', $sidecars->get_error_message());
				return $sidecars;
			}
			return true;
		} finally {
			Aligera_Locks::release($lock);
		}
	}

	public static function has_backup($attachment_id) {
		$saved = get_post_meta($attachment_id, '_aligera_backup', true);
		return is_array($saved) && count($saved) > 0;
	}

	public static function delete_all() {
		Aligera_Files::remove_tree(self::root());
		global $wpdb;
		$wpdb->delete($wpdb->postmeta, array('meta_key' => '_aligera_backup'));
		Aligera_Files::protect(self::root());
	}

	public static function verify_record($saved) {
		if (!is_array($saved) || !$saved) {
			return new WP_Error('aligera_backup', 'No hay una copia original completa. No se ha modificado la foto.');
		}
		foreach ($saved as $item) {
			if (!is_array($item) || empty($item['source']) || empty($item['backup']) || empty($item['hash'])) {
				return new WP_Error('aligera_backup', 'La copia original está incompleta. No se ha modificado la foto.');
			}
			$backup = Aligera_Files::absolute($item['backup']);
			if (!is_file($backup) || (int) filesize($backup) !== (int) $item['bytes'] || !hash_equals((string) $item['hash'], (string) md5_file($backup))) {
				return new WP_Error('aligera_backup', 'La copia original no coincide. No se ha modificado la foto.');
			}
		}
		return true;
	}

	private static function append_missing($attachment_id, $paths, $existing) {
		$known = array();
		$used_names = array();
		foreach ($existing as $item) {
			if (!empty($item['source'])) {
				$known[$item['source']] = true;
			}
			if (!empty($item['backup'])) {
				$used_names[basename($item['backup'])] = true;
			}
		}
		$dir_relative = 'aligera-backup/' . (int) $attachment_id;
		if (!wp_mkdir_p(Aligera_Files::absolute($dir_relative))) {
			return new WP_Error('aligera_backup', 'No se pudo crear la carpeta de copias. No se ha modificado la foto.');
		}
		$saved = $existing;
		$created = array();
		foreach ($paths as $path) {
			if (!is_file($path)) {
				continue;
			}
			$relative = Aligera_Files::relative($path);
			if ($relative === '') {
				self::rollback($created);
				return new WP_Error('aligera_backup', 'Hay un archivo fuera de la carpeta de subidas. No se ha modificado la foto.');
			}
			if (isset($known[$relative])) {
				continue;
			}
			$name = basename($path);
			if (isset($used_names[$name])) {
				$name = substr(md5($relative), 0, 8) . '-' . $name;
			}
			$used_names[$name] = true;
			$backup_relative = $dir_relative . '/' . $name;
			$destination = Aligera_Files::absolute($backup_relative);
			if (is_file($destination)) {
				self::rollback($created);
				return new WP_Error('aligera_backup', 'La copia de ' . basename($path) . ' chocaría con otro archivo. No se ha modificado la foto.');
			}
			$hash = Aligera_Formats::verified_copy($path, $destination);
			if ($hash === false) {
				self::rollback($created);
				return new WP_Error('aligera_backup', 'Falló la copia de ' . basename($path) . '. No se ha modificado la foto.');
			}
			$created[] = $destination;
			$saved[] = array(
				'source' => $relative,
				'backup' => $backup_relative,
				'hash' => $hash,
				'bytes' => (int) filesize($path),
			);
			$known[$relative] = true;
		}
		if (!$created) {
			return true;
		}
		update_post_meta($attachment_id, '_aligera_backup', $saved);
		$valid = self::verify_record(get_post_meta($attachment_id, '_aligera_backup', true));
		if (is_wp_error($valid)) {
			update_post_meta($attachment_id, '_aligera_backup', $existing);
			self::rollback($created);
			return $valid;
		}
		return true;
	}

	private static function restore_blocked($attachment_id, $saved) {
		foreach ($saved as $item) {
			$relative = (string) $item['source'];
			$claimants = Aligera_Files::other_claimants($attachment_id, $relative);
			if (is_wp_error($claimants)) {
				return $claimants;
			}
			if ($claimants) {
				return new WP_Error('aligera_restore', 'Otra imagen ocupa ' . basename($relative) . '. No se ha restaurado nada y la copia original se conserva.');
			}
			$absolute = Aligera_Files::absolute($relative);
			$current = is_file($absolute) ? md5_file($absolute) : '';
			if ($current !== '' && !self::attachment_claims($attachment_id, $relative) && !hash_equals((string) $item['hash'], (string) $current)) {
				return new WP_Error('aligera_restore', 'Hay un archivo distinto en ' . basename($relative) . '. No se ha restaurado nada y la copia original se conserva.');
			}
		}
		return true;
	}

	private static function attachment_claims($attachment_id, $relative) {
		$main = (string) get_post_meta($attachment_id, '_wp_attached_file', true);
		if ($main === $relative) {
			return true;
		}
		$metadata = wp_get_attachment_metadata($attachment_id);
		return Aligera_Files::metadata_claims(is_array($metadata) ? $metadata : array(), $relative);
	}

	private static function rollback($created) {
		foreach ($created as $path) {
			if (is_file($path)) {
				unlink($path);
			}
		}
	}

	private static function refresh_metadata($attachment_id) {
		$metadata = wp_get_attachment_metadata($attachment_id);
		if (!is_array($metadata)) {
			$metadata = array();
		}
		$main = get_attached_file($attachment_id);
		if ($main && is_file($main)) {
			$size = getimagesize($main);
			if ($size) {
				$metadata['width'] = $size[0];
				$metadata['height'] = $size[1];
				$metadata['filesize'] = filesize($main);
			}
		}
		if ($main && !empty($metadata['sizes']) && is_array($metadata['sizes'])) {
			$base = dirname($main);
			foreach ($metadata['sizes'] as $name => $size) {
				if (empty($size['file'])) {
					continue;
				}
				$path = $base . '/' . $size['file'];
				if (!is_file($path)) {
					continue;
				}
				$info = getimagesize($path);
				if ($info) {
					$metadata['sizes'][$name]['width'] = $info[0];
					$metadata['sizes'][$name]['height'] = $info[1];
				}
				$metadata['sizes'][$name]['filesize'] = filesize($path);
			}
		}
		wp_update_attachment_metadata($attachment_id, $metadata);
	}

	private static function remove_registered_sidecars($attachment_id) {
		$registry = get_post_meta($attachment_id, '_aligera_sidecars', true);
		if (!is_array($registry) || !$registry) {
			delete_post_meta($attachment_id, '_aligera_sidecars');
			return true;
		}
		foreach ($registry as $relative => $hash) {
			if (!is_string($relative) || !is_string($hash) || $hash === '') {
				return new WP_Error('aligera_sidecar', 'El registro de conversiones está incompleto. No se ha borrado ningún archivo vecino.');
			}
			if (!preg_match('/\.(jpe?g|png|gif|webp|avif)\.(webp|avif)$/i', $relative)) {
				return new WP_Error('aligera_sidecar', 'Hay una ruta registrada que no es una conversión de Aligera. No se ha borrado.');
			}
			$absolute = Aligera_Files::absolute($relative);
			if (!is_file($absolute)) {
				continue;
			}
			if (!hash_equals($hash, (string) md5_file($absolute))) {
				return new WP_Error('aligera_sidecar', 'Un archivo vecino ya no coincide con el que creó Aligera. Se dejó en su sitio.');
			}
			unlink($absolute);
		}
		delete_post_meta($attachment_id, '_aligera_sidecars');
		return true;
	}

	private static function clear_status($attachment_id) {
		foreach (array('_aligera_status', '_aligera_before_main', '_aligera_after_main', '_aligera_before_all', '_aligera_after_all', '_aligera_note') as $key) {
			delete_post_meta($attachment_id, $key);
		}
	}
}
