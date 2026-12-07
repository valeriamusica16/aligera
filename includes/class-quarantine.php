<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Quarantine {
	const OPTION = 'aligera_quarantine';

	public static function root() {
		return Aligera_Files::absolute('aligera-cuarentena');
	}

	public static function index() {
		$index = get_option(self::OPTION, array());
		if (!is_array($index)) {
			return array();
		}
		$clean = array();
		foreach ($index as $item) {
			if (empty($item['id'])) {
				continue;
			}
			$id = (int) $item['id'];
			if (!is_file(self::root() . '/' . $id . '/manifest.json')) {
				continue;
			}
			$clean[] = array(
				'id' => $id,
				'title' => isset($item['title']) ? (string) $item['title'] : ('Imagen ' . $id),
				'bytes' => isset($item['bytes']) ? (int) $item['bytes'] : 0,
				'date' => isset($item['date']) ? (string) $item['date'] : '',
			);
		}
		return $clean;
	}

	public static function register_status() {
		register_post_status('aligera-quarentena', array(
			'label' => 'Papelera de Aligera',
			'public' => false,
			'internal' => false,
			'private' => true,
			'exclude_from_search' => true,
			'show_in_admin_all_list' => false,
			'show_in_admin_status_list' => false,
		));
	}

	public static function hold($attachment_id) {
		$attachment_id = (int) $attachment_id;
		$post = get_post($attachment_id);
		if (!$post || $post->post_type !== 'attachment') {
			return new WP_Error('aligera_missing', 'Esa foto ya no está en la biblioteca.');
		}
		if ($post->post_status === 'aligera-quarentena') {
			return new WP_Error('aligera_held', 'Esa foto ya está en la papelera de Aligera.');
		}
		if (!wp_attachment_is_image($attachment_id)) {
			return new WP_Error('aligera_type', 'Solo se apartan imágenes.');
		}
		if (!current_user_can('delete_post', $attachment_id)) {
			return new WP_Error('aligera_cap', 'No tienes permiso para quitar esa foto.');
		}
		$blocked = Aligera_Scanner::block_reason($attachment_id);
		if (is_wp_error($blocked)) {
			return $blocked;
		}
		$main = get_attached_file($attachment_id);
		if (!$main || !is_file($main)) {
			return new WP_Error('aligera_file', 'No se encontró el archivo.');
		}
		$paths = Aligera_Files::attachment_paths($attachment_id);
		$lock = Aligera_Locks::acquire($attachment_id, $paths);
		if (is_wp_error($lock)) {
			return $lock;
		}
		try {
		$root = self::root() . '/' . $attachment_id;
		Aligera_Files::protect(self::root());
		if (is_dir($root)) {
			Aligera_Files::remove_tree($root);
		}
		wp_mkdir_p($root);
		$files = array();
		foreach ($paths as $path) {
			$relative = Aligera_Files::relative($path);
			if ($relative === '') {
				Aligera_Files::remove_tree($root);
				return new WP_Error('aligera_copy', 'Hay un archivo fuera de la carpeta de subidas. No se ha apartado nada.');
			}
			$hash = Aligera_Formats::verified_copy($path, $root . '/' . $relative);
			if ($hash === false) {
				Aligera_Files::remove_tree($root);
				return new WP_Error('aligera_copy', 'No se pudo copiar ' . basename($path) . '. No se ha apartado nada.');
			}
			$files[] = array(
				'relative' => $relative,
				'hash' => $hash,
				'bytes' => (int) filesize($path),
			);
		}
		if (!$files) {
			Aligera_Files::remove_tree($root);
			return new WP_Error('aligera_copy', 'No se pudo guardar la copia. No se ha apartado nada.');
		}
		global $wpdb;
		$meta_rows = $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d", $attachment_id), ARRAY_A);
		if (!empty($wpdb->last_error) || !is_array($meta_rows)) {
			Aligera_Files::remove_tree($root);
			return new WP_Error('aligera_copy', 'No se pudieron leer los datos de la foto. No se ha apartado nada.');
		}
		$meta = array();
		foreach ($meta_rows as $row) {
			$meta[$row['meta_key']][] = $row['meta_value'];
		}
		$terms = array();
		$taxonomies = get_object_taxonomies('attachment');
		$term_rows = $taxonomies ? wp_get_object_terms($attachment_id, $taxonomies) : array();
		if (is_wp_error($term_rows)) {
			Aligera_Files::remove_tree($root);
			return new WP_Error('aligera_copy', 'No se pudieron leer las relaciones de la foto. No se ha apartado nada.');
		}
		foreach ($term_rows as $term) {
			$terms[$term->taxonomy][] = (int) $term->term_id;
		}
		$manifest = array(
			'id' => $attachment_id,
			'post' => array(
				'post_title' => $post->post_title,
				'post_name' => $post->post_name,
				'post_status' => $post->post_status,
				'post_mime_type' => $post->post_mime_type,
				'post_content' => $post->post_content,
				'post_excerpt' => $post->post_excerpt,
				'post_parent' => (int) $post->post_parent,
				'menu_order' => (int) $post->menu_order,
				'guid' => $post->guid,
			),
			'meta' => $meta,
			'terms' => $terms,
			'relative_file' => Aligera_Files::relative($main),
			'files' => $files,
			'bytes' => (int) filesize($main),
			'date' => current_time('mysql'),
		);
		$encoded = wp_json_encode($manifest);
		if (!is_string($encoded) || $encoded === '' || file_put_contents($root . '/manifest.json', $encoded) === false) {
			Aligera_Files::remove_tree($root);
			return new WP_Error('aligera_copy', 'No se pudo guardar la ficha. No se ha apartado nada.');
		}
		$check = self::read_manifest($root);
		if (!$check || (int) $check['id'] !== $attachment_id || !self::files_match($check, $root)) {
			Aligera_Files::remove_tree($root);
			return new WP_Error('aligera_copy', 'La copia no coincide con la foto. No se ha apartado nada.');
		}
		foreach ($files as $file) {
			$absolute = Aligera_Files::absolute($file['relative']);
			if (!is_file($absolute) || !hash_equals($file['hash'], (string) md5_file($absolute)) || !unlink($absolute)) {
				if (!self::put_back($files, $root)) {
					return new WP_Error('aligera_delete', 'No se pudo apartar todos los archivos. La copia sigue guardada.');
				}
				Aligera_Files::remove_tree($root);
				return new WP_Error('aligera_delete', 'No se pudo apartar todos los archivos. La foto sigue en su sitio.');
			}
		}
		$updated = $wpdb->update($wpdb->posts, array('post_status' => 'aligera-quarentena'), array('ID' => $attachment_id, 'post_type' => 'attachment'));
		clean_post_cache($attachment_id);
		if ($updated === false) {
			if (self::put_back($files, $root)) {
				Aligera_Files::remove_tree($root);
				return new WP_Error('aligera_delete', 'No se pudo ocultar la ficha. La foto sigue en su sitio.');
			}
			return new WP_Error('aligera_delete', 'No se pudo ocultar la ficha. La copia sigue guardada.');
		}
		$index = self::index();
		$index[] = array(
			'id' => $attachment_id,
			'title' => $post->post_title !== '' ? $post->post_title : ('Imagen ' . $attachment_id),
			'bytes' => (int) filesize($root . '/' . $manifest['relative_file']),
			'date' => $manifest['date'],
		);
		update_option(self::OPTION, $index, false);
		return $attachment_id;
		} finally {
			Aligera_Locks::release($lock);
		}
	}

	public static function restore($old_id) {
		$old_id = (int) $old_id;
		$root = self::root() . '/' . $old_id;
		$manifest = self::read_manifest($root);
		if (!$manifest || (int) $manifest['id'] !== $old_id) {
			return new WP_Error('aligera_manifest', 'No se encontró la copia.');
		}
		$post = get_post($old_id);
		if (!$post || $post->post_type !== 'attachment' || (int) $post->ID !== $old_id) {
			return new WP_Error('aligera_identity', 'La ficha original ya no está. No se ha creado otra imagen y la copia sigue guardada.');
		}
		$paths = array();
		foreach ($manifest['files'] as $file) {
			if (!empty($file['relative'])) {
				$paths[] = Aligera_Files::absolute($file['relative']);
			}
		}
		$lock = Aligera_Locks::acquire($old_id, $paths);
		if (is_wp_error($lock)) {
			return $lock;
		}
		try {
		foreach ($manifest['files'] as $file) {
			if (empty($file['relative']) || empty($file['hash'])) {
				return new WP_Error('aligera_restore', 'La ficha de la copia está incompleta. No se ha borrado.');
			}
			$from = $root . '/' . $file['relative'];
			$to = Aligera_Files::absolute($file['relative']);
			if (!wp_mkdir_p(dirname($to))) {
				return new WP_Error('aligera_restore', 'No se pudo preparar la carpeta. La copia sigue guardada.');
			}
			$hash = Aligera_Formats::verified_copy($from, $to);
			if ($hash === false || !hash_equals((string) $file['hash'], (string) $hash)) {
				return new WP_Error('aligera_restore', 'La devolución de ' . basename($file['relative']) . ' no coincide. La copia sigue guardada.');
			}
		}
		$status = isset($manifest['post']['post_status']) ? (string) $manifest['post']['post_status'] : 'inherit';
		if ($status === '' || $status === 'aligera-quarentena') {
			$status = 'inherit';
		}
		global $wpdb;
		$updated = $wpdb->update($wpdb->posts, array('post_status' => $status), array('ID' => $old_id, 'post_type' => 'attachment'));
		clean_post_cache($old_id);
		if ($updated === false) {
			return new WP_Error('aligera_restore', 'Los archivos volvieron, pero la ficha no recuperó su estado. La copia sigue guardada.');
		}
		$main = get_attached_file($old_id);
		$expected = '';
		foreach ($manifest['files'] as $file) {
			if ($file['relative'] === $manifest['relative_file']) {
				$expected = $file['hash'];
			}
		}
		if (!$main || !is_file($main) || ($expected !== '' && !hash_equals($expected, (string) md5_file($main)))) {
			return new WP_Error('aligera_restore', 'La foto no quedó en su dirección original. La copia sigue guardada.');
		}
		self::remove_entry($old_id);
		Aligera_Files::remove_tree($root);
		return $old_id;
		} finally {
			Aligera_Locks::release($lock);
		}
	}

	public static function purge($old_id) {
		$old_id = (int) $old_id;
		$lock = Aligera_Locks::acquire($old_id, array());
		if (is_wp_error($lock)) {
			return $lock;
		}
		try {
		$post = get_post($old_id);
		if ($post && $post->post_type === 'attachment') {
			if ($post->post_status !== 'aligera-quarentena') {
				return new WP_Error('aligera_purge', 'Esa foto no está en la papelera de Aligera.');
			}
			$deleted = wp_delete_attachment($old_id, true);
			if (!$deleted) {
				return new WP_Error('aligera_purge', 'No se pudo borrar la ficha. La copia sigue guardada.');
			}
		}
		Aligera_Files::remove_tree(self::root() . '/' . $old_id);
		self::remove_entry($old_id);
		return true;
		} finally {
			Aligera_Locks::release($lock);
		}
	}

	private static function read_manifest($root) {
		$file = $root . '/manifest.json';
		if (!is_file($file)) {
			return null;
		}
		$decoded = json_decode(file_get_contents($file), true);
		if (!is_array($decoded) || empty($decoded['id']) || empty($decoded['relative_file']) || empty($decoded['files']) || !is_array($decoded['files'])) {
			return null;
		}
		return $decoded;
	}

	private static function files_match($manifest, $root) {
		foreach ($manifest['files'] as $file) {
			if (!is_array($file) || empty($file['relative']) || empty($file['hash'])) {
				return false;
			}
			$path = $root . '/' . $file['relative'];
			if (!is_file($path) || (int) filesize($path) !== (int) $file['bytes'] || !hash_equals((string) $file['hash'], (string) md5_file($path))) {
				return false;
			}
		}
		return true;
	}

	private static function put_back($files, $root) {
		$ok = true;
		foreach ($files as $file) {
			$from = $root . '/' . $file['relative'];
			$to = Aligera_Files::absolute($file['relative']);
			if (!is_dir(dirname($to)) && !wp_mkdir_p(dirname($to))) {
				$ok = false;
				continue;
			}
			$hash = Aligera_Formats::verified_copy($from, $to);
			if ($hash === false || !hash_equals((string) $file['hash'], (string) $hash)) {
				$ok = false;
			}
		}
		return $ok;
	}

	private static function remove_entry($old_id) {
		$index = self::index();
		$next = array();
		foreach ($index as $item) {
			if ((int) $item['id'] !== (int) $old_id) {
				$next[] = $item;
			}
		}
		update_option(self::OPTION, $next, false);
	}
}
