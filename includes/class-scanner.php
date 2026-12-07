<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Scanner {
	public static function step($cursor) {
		@set_time_limit(60);
		if ($cursor === '') {
			delete_transient(self::key());
		}
		$state = get_transient(self::key());
		if (!is_array($state)) {
			if ($cursor !== '') {
				return new WP_Error('aligera_scan', 'La búsqueda se interrumpió. Empieza de nuevo.');
			}
			$state = self::initial_state();
		}
		$state = self::advance($state);
		if (!empty($state['done'])) {
			delete_transient(self::key());
			return array(
				'done' => true,
				'message' => 'Búsqueda terminada.',
				'result' => $state['result'],
			);
		}
		set_transient(self::key(), $state, 30 * MINUTE_IN_SECONDS);
		return array(
			'done' => false,
			'message' => $state['message'],
			'result' => null,
		);
	}

	private static function key() {
		return 'aligera_scan_' . get_current_user_id();
	}

	private static function initial_state() {
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT p.ID, p.post_title, p.post_date, p.post_mime_type, pm.meta_value AS file
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type LIKE 'image/%'
			ORDER BY p.ID ASC",
			ARRAY_A
		);
		$images = array();
		if (is_array($rows)) {
			foreach ($rows as $row) {
				$file = (string) $row['file'];
				$images[] = array(
					'id' => (int) $row['ID'],
					'title' => (string) $row['post_title'],
					'date' => (string) $row['post_date'],
					'mime' => (string) $row['post_mime_type'],
					'file' => $file,
					'paths' => array($file),
					'bytes' => 0,
					'hash' => '',
				);
			}
		}
		return array(
			'phase' => 'meta',
			'images' => $images,
			'index' => 0,
			'post_offset' => 0,
			'meta_offset' => 0,
			'option_offset' => 0,
			'term_offset' => 0,
			'theme_offset' => 0,
			'theme_files' => array(),
			'theme_ready' => false,
			'coverage' => array(),
			'coverage_failed' => false,
			'used_ids' => array(),
			'used_paths' => array(),
			'message' => 'Leyendo la biblioteca…',
			'done' => false,
			'result' => null,
		);
	}

	private static function advance($state) {
		if ($state['phase'] === 'meta') {
			return self::phase_meta($state);
		}
		if ($state['phase'] === 'refs') {
			self::apply_references($state);
			self::mark_done($state, 'refs');
			$state['phase'] = 'content';
			$state['message'] = 'Leyendo páginas, borradores y revisiones…';
			return $state;
		}
		if ($state['phase'] === 'content') {
			return self::phase_content($state);
		}
		if ($state['phase'] === 'meta_scan') {
			return self::phase_meta_scan($state);
		}
		if ($state['phase'] === 'options') {
			return self::phase_options($state);
		}
		if ($state['phase'] === 'terms') {
			return self::phase_terms($state);
		}
		if ($state['phase'] === 'theme') {
			return self::phase_theme($state);
		}
		if ($state['phase'] === 'hash') {
			return self::phase_hash($state);
		}
		$state['result'] = self::classify($state);
		$state['done'] = true;
		$state['message'] = 'Búsqueda terminada.';
		return $state;
	}

	private static function phase_meta($state) {
		$total = count($state['images']);
		$slice = array_slice($state['images'], (int) $state['index'], 40, true);
		if (!$slice) {
			self::mark_done($state, 'library');
			$state['phase'] = 'refs';
			$state['index'] = 0;
			$state['message'] = 'Buscando el logo, los productos y las páginas…';
			return $state;
		}
		global $wpdb;
		$ids = array();
		foreach ($slice as $image) {
			$ids[] = (int) $image['id'];
		}
		$placeholders = implode(',', array_fill(0, count($ids), '%d'));
		$metas = $wpdb->get_results($wpdb->prepare(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND post_id IN ($placeholders)",
			...$ids
		), ARRAY_A);
		if (!self::mark_query($state, 'library') || !is_array($metas)) {
			$state['coverage_failed'] = true;
			$state['coverage']['library'] = 'error';
			$metas = array();
		}
		$by_id = array();
		if (is_array($metas)) {
			foreach ($metas as $meta) {
				$by_id[(int) $meta['post_id']] = maybe_unserialize($meta['meta_value']);
			}
		}
		foreach ($slice as $offset => $image) {
			$meta = isset($by_id[$image['id']]) ? $by_id[$image['id']] : null;
			if (is_array($meta)) {
				$dir = strpos($image['file'], '/') !== false ? dirname($image['file']) : '';
				$prefix = $dir === '' ? '' : $dir . '/';
				if (!empty($meta['original_image'])) {
					$image['paths'][] = $prefix . $meta['original_image'];
				}
				if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
					foreach ($meta['sizes'] as $size) {
						if (!empty($size['file'])) {
							$image['paths'][] = $prefix . $size['file'];
						}
					}
				}
			}
			$image['paths'] = array_values(array_unique($image['paths']));
			$state['images'][$offset] = $image;
		}
		$state['index'] = (int) $state['index'] + count($slice);
		$state['message'] = 'Revisando archivos… ' . min((int) $state['index'], $total) . ' de ' . $total;
		return $state;
	}

	private static function apply_references(&$state) {
		global $wpdb;
		$thumbs = $wpdb->get_col("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id'");
		if (!self::mark_query($state, 'refs')) {
			return;
		}
		self::absorb_ids($state, $thumbs);
		$galleries = $wpdb->get_col("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_product_image_gallery'");
		if (!self::mark_query($state, 'refs')) {
			return;
		}
		if (is_array($galleries)) {
			foreach ($galleries as $gallery) {
				self::absorb_ids($state, explode(',', (string) $gallery));
			}
		}
		$keyed = $wpdb->get_col(
			"SELECT meta_value FROM {$wpdb->postmeta}
			WHERE (meta_key LIKE '%thumbnail_id' OR meta_key LIKE '%image_id' OR meta_key LIKE '%image-id')
			AND meta_value REGEXP '^[0-9]+$'"
		);
		if (!self::mark_query($state, 'refs')) {
			return;
		}
		self::absorb_ids($state, $keyed);
		$terms = $wpdb->get_col("SELECT meta_value FROM {$wpdb->termmeta} WHERE meta_key IN ('thumbnail_id','_thumbnail_id')");
		if (!self::mark_query($state, 'refs')) {
			return;
		}
		self::absorb_ids($state, $terms);
		self::absorb_ids($state, array(get_option('site_icon'), get_theme_mod('custom_logo'), get_option('woocommerce_placeholder_image')));
		self::absorb_text($state, (string) wp_get_custom_css());
		self::mark_query($state, 'refs');
	}

	private static function phase_content($state) {
		global $wpdb;
		$limit = 40;
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT ID, post_content FROM {$wpdb->posts}
			WHERE post_type != 'attachment'
			AND post_status != 'auto-draft'
			AND post_content != ''
			AND ID > %d
			ORDER BY ID ASC
			LIMIT %d",
			(int) $state['post_offset'],
			$limit
		), ARRAY_A);
		if (!self::mark_query($state, 'content') || !is_array($rows)) {
			$state['coverage_failed'] = true;
			$state['coverage']['content'] = 'error';
			$state['phase'] = 'meta_scan';
			$state['meta_offset'] = 0;
			$state['message'] = 'La lectura de páginas falló. No se podrá apartar nada.';
			return $state;
		}
		$last = (int) $state['post_offset'];
		foreach ($rows as $row) {
			self::absorb_text($state, (string) $row['post_content']);
			$last = (int) $row['ID'];
		}
		if (count($rows) < $limit) {
			self::mark_done($state, 'content');
			$state['phase'] = 'meta_scan';
			$state['meta_offset'] = 0;
			$state['message'] = 'Revisando metadatos, incluidos los que solo guardan un número…';
			return $state;
		}
		$state['post_offset'] = $last;
		$state['message'] = 'Leyendo páginas, borradores y revisiones…';
		return $state;
	}

	private static function phase_meta_scan($state) {
		global $wpdb;
		$limit = 30;
		$excluded = array('_wp_attached_file', '_wp_attachment_metadata', '_aligera_backup', '_aligera_sidecars', '_wp_attachment_backup_sizes');
		$placeholders = implode(',', array_fill(0, count($excluded), '%s'));
		$args = array_merge(array((int) $state['meta_offset']), $excluded, array($limit));
		$sql = "SELECT meta_id, meta_value FROM {$wpdb->postmeta}
			WHERE meta_id > %d
			AND meta_key NOT IN ($placeholders)
			ORDER BY meta_id ASC
			LIMIT %d";
		$rows = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);
		if (!self::mark_query($state, 'meta') || !is_array($rows)) {
			$state['coverage_failed'] = true;
			$state['coverage']['meta'] = 'error';
			$state['phase'] = 'options';
			$state['option_offset'] = 0;
			$state['message'] = 'La lectura de metadatos falló. No se podrá apartar nada.';
			return $state;
		}
		$last = (int) $state['meta_offset'];
		foreach ($rows as $row) {
			$value = (string) $row['meta_value'];
			self::absorb_text($state, $value);
			if (preg_match('/^\d+$/', $value)) {
				self::absorb_ids($state, array($value));
			}
			$last = (int) $row['meta_id'];
		}
		if (count($rows) < $limit) {
			self::mark_done($state, 'meta');
			$state['phase'] = 'options';
			$state['option_offset'] = 0;
			$state['message'] = 'Revisando opciones del sitio y del maquetador…';
			return $state;
		}
		$state['meta_offset'] = $last;
		$state['message'] = 'Revisando metadatos…';
		return $state;
	}

	private static function phase_hash($state) {
		$total = count($state['images']);
		$index = (int) $state['index'];
		$end = min($total, $index + 8);
		for ($i = $index; $i < $end; $i++) {
			$absolute = Aligera_Files::absolute($state['images'][$i]['file']);
			if (is_file($absolute)) {
				$state['images'][$i]['bytes'] = (int) filesize($absolute);
				$state['images'][$i]['hash'] = md5_file($absolute);
			}
		}
		$state['index'] = $end;
		if ($end >= $total) {
			$state['phase'] = 'classify';
			$state['message'] = 'Preparando el resultado…';
			return $state;
		}
		$state['message'] = 'Comparando archivos repetidos… ' . $end . ' de ' . $total;
		return $state;
	}

	private static function classify($state) {
		$groups = array();
		foreach ($state['images'] as $image) {
			if ($image['hash'] === '') {
				continue;
			}
			$groups[$image['hash']][] = $image;
		}
		$duplicates = array();
		foreach ($groups as $hash => $images) {
			if (count($images) < 2) {
				continue;
			}
			$items = array();
			$keep = 0;
			foreach ($images as $image) {
				$used = self::image_used($image, $state);
				$item = self::present($image, $used);
				$items[] = $item;
				if ($used && $keep === 0) {
					$keep = $item['id'];
				}
			}
			if ($keep === 0 && $items) {
				$keep = $items[0]['id'];
			}
			$duplicates[] = array(
				'hash' => $hash,
				'keep_id' => $keep,
				'items' => $items,
			);
		}
		$safe = self::can_offer_unused(isset($state['coverage']) ? $state['coverage'] : array(), !empty($state['coverage_failed']));
		$unused = array();
		if ($safe) {
			foreach ($state['images'] as $image) {
				if (self::image_used($image, $state)) {
					continue;
				}
				$unused[] = self::present($image, false);
			}
		} else {
			foreach ($duplicates as $index => $group) {
				foreach ($group['items'] as $item_index => $item) {
					$duplicates[$index]['items'][$item_index]['used'] = true;
				}
			}
		}
		return array(
			'total' => count($state['images']),
			'unused' => $unused,
			'duplicates' => $duplicates,
			'safe' => $safe,
			'notice' => $safe ? '' : 'La búsqueda no cubrió todas las fuentes. No se ofrece ninguna foto para apartar.',
			'coverage' => self::public_coverage(isset($state['coverage']) ? $state['coverage'] : array()),
		);
	}

	private static function image_used($image, $state) {
		if (!empty($state['used_ids'][$image['id']])) {
			return true;
		}
		foreach ($image['paths'] as $path) {
			if (!empty($state['used_paths'][$path])) {
				return true;
			}
		}
		return false;
	}

	private static function present($image, $used) {
		$id = (int) $image['id'];
		$thumb = wp_get_attachment_image_url($id, 'thumbnail');
		$url = wp_get_attachment_url($id);
		$title = trim((string) $image['title']);
		return array(
			'id' => $id,
			'title' => $title !== '' ? $title : ('Imagen ' . $id),
			'date' => $image['date'] ? mysql2date('d/m/Y', $image['date']) : '',
			'bytes' => (int) $image['bytes'],
			'thumb' => $thumb ? $thumb : ($url ? $url : ''),
			'url' => $url ? $url : '',
			'used' => (bool) $used,
		);
	}

	private static function absorb_ids(&$state, $ids) {
		if (!is_array($ids)) {
			return;
		}
		foreach ($ids as $id) {
			$id = (int) $id;
			if ($id > 0) {
				$state['used_ids'][$id] = true;
			}
		}
	}

	private static function absorb_text(&$state, $text) {
		if ($text === '') {
			return;
		}
		foreach (Aligera_Formats::extract_attachment_ids($text) as $id => $unused) {
			$state['used_ids'][(int) $id] = true;
		}
		foreach (Aligera_Formats::extract_upload_paths($text) as $path => $unused) {
			$state['used_paths'][$path] = true;
		}
	}

	private static function phase_options($state) {
		global $wpdb;
		$limit = 20;
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT option_id, option_value FROM {$wpdb->options}
			WHERE option_id > %d
			AND option_name NOT LIKE %s
			AND option_name NOT LIKE %s
			ORDER BY option_id ASC
			LIMIT %d",
			(int) $state['option_offset'],
			$wpdb->esc_like('_transient_') . '%',
			$wpdb->esc_like('_site_transient_') . '%',
			$limit
		), ARRAY_A);
		if (!self::mark_query($state, 'options') || !is_array($rows)) {
			$state['coverage_failed'] = true;
			$state['coverage']['options'] = 'error';
			$state['phase'] = 'terms';
			$state['term_offset'] = 0;
			$state['message'] = 'La lectura de opciones falló. No se podrá apartar nada.';
			return $state;
		}
		$last = (int) $state['option_offset'];
		foreach ($rows as $row) {
			self::absorb_text($state, (string) $row['option_value']);
			$last = (int) $row['option_id'];
		}
		if (count($rows) < $limit) {
			self::mark_done($state, 'options');
			$state['phase'] = 'terms';
			$state['term_offset'] = 0;
			$state['message'] = 'Revisando categorías e idiomas…';
			return $state;
		}
		$state['option_offset'] = $last;
		$state['message'] = 'Revisando opciones del sitio y del maquetador…';
		return $state;
	}

	private static function phase_terms($state) {
		global $wpdb;
		$limit = 40;
		if (empty($state['term_desc'])) {
			$rows = $wpdb->get_results($wpdb->prepare(
				"SELECT meta_id, meta_value FROM {$wpdb->termmeta} WHERE meta_id > %d ORDER BY meta_id ASC LIMIT %d",
				(int) $state['term_offset'],
				$limit
			), ARRAY_A);
			if (!self::mark_query($state, 'terms') || !is_array($rows)) {
				$state['coverage_failed'] = true;
				$state['coverage']['terms'] = 'error';
				$state['phase'] = 'theme';
				$state['message'] = 'La lectura de categorías falló. No se podrá apartar nada.';
				return $state;
			}
			$last = (int) $state['term_offset'];
			foreach ($rows as $row) {
				$value = (string) $row['meta_value'];
				self::absorb_text($state, $value);
				if (preg_match('/^\d+$/', $value)) {
					self::absorb_ids($state, array($value));
				}
				$last = (int) $row['meta_id'];
			}
			if (count($rows) < $limit) {
				$state['term_desc'] = true;
				$state['term_offset'] = 0;
			} else {
				$state['term_offset'] = $last;
			}
			$state['message'] = 'Revisando categorías e idiomas…';
			return $state;
		}
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT term_taxonomy_id, description FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id > %d AND description != '' ORDER BY term_taxonomy_id ASC LIMIT %d",
			(int) $state['term_offset'],
			$limit
		), ARRAY_A);
		if (!self::mark_query($state, 'terms') || !is_array($rows)) {
			$state['coverage_failed'] = true;
			$state['coverage']['terms'] = 'error';
			$state['phase'] = 'theme';
			$state['message'] = 'La lectura de categorías falló. No se podrá apartar nada.';
			return $state;
		}
		$last = (int) $state['term_offset'];
		foreach ($rows as $row) {
			self::absorb_text($state, (string) $row['description']);
			$last = (int) $row['term_taxonomy_id'];
		}
		if (count($rows) < $limit) {
			self::mark_done($state, 'terms');
			$state['phase'] = 'theme';
			$state['message'] = 'Revisando el tema y los estilos…';
			return $state;
		}
		$state['term_offset'] = $last;
		$state['message'] = 'Revisando categorías e idiomas…';
		return $state;
	}

	private static function phase_theme($state) {
		if (empty($state['theme_ready'])) {
			$files = self::theme_files();
			if ($files === false) {
				$state['coverage_failed'] = true;
				$state['coverage']['theme'] = 'error';
				$state['phase'] = 'hash';
				$state['index'] = 0;
				$state['message'] = 'No se pudo leer el tema. No se podrá apartar nada.';
				return $state;
			}
			$state['theme_files'] = $files;
			$state['theme_ready'] = true;
			$state['theme_offset'] = 0;
		}
		$offset = (int) $state['theme_offset'];
		$batch = array_slice($state['theme_files'], $offset, 8);
		foreach ($batch as $file) {
			$text = is_readable($file) ? file_get_contents($file) : false;
			if ($text === false) {
				$state['coverage_failed'] = true;
				$state['coverage']['theme'] = 'error';
				$state['phase'] = 'hash';
				$state['index'] = 0;
				$state['message'] = 'No se pudo leer un archivo del tema. No se podrá apartar nada.';
				return $state;
			}
			self::absorb_text($state, $text);
		}
		$offset += count($batch);
		if ($offset >= count($state['theme_files'])) {
			self::mark_done($state, 'theme');
			$state['phase'] = 'hash';
			$state['index'] = 0;
			$state['message'] = 'Comparando archivos repetidos…';
			return $state;
		}
		$state['theme_offset'] = $offset;
		$state['message'] = 'Revisando el tema y los estilos…';
		return $state;
	}

	private static function theme_files() {
		$roots = array(get_stylesheet_directory(), get_template_directory());
		$uploads = wp_upload_dir();
		if (empty($uploads['error']) && !empty($uploads['basedir'])) {
			$roots[] = $uploads['basedir'] . '/elementor/css';
		}
		$found = array();
		foreach (array_unique($roots) as $root) {
			if (!is_dir($root)) {
				continue;
			}
			if (!is_readable($root)) {
				return false;
			}
			try {
				$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
			} catch (Exception $exception) {
				return false;
			}
			foreach ($iterator as $file) {
				if (!$file->isFile()) {
					continue;
				}
				$ext = strtolower($file->getExtension());
				if (!in_array($ext, array('php', 'css', 'js', 'json'), true)) {
					continue;
				}
				$found[] = $file->getPathname();
				if (count($found) > 500) {
					return false;
				}
			}
		}
		return $found;
	}

	private static function mark_query(&$state, $source) {
		global $wpdb;
		if (!empty($wpdb->last_error)) {
			$state['coverage_failed'] = true;
			$state['coverage'][$source] = 'error';
			return false;
		}
		return true;
	}

	private static function mark_done(&$state, $source) {
		if (empty($state['coverage'][$source]) || $state['coverage'][$source] !== 'error') {
			$state['coverage'][$source] = 'ok';
		}
	}

	public static function can_offer_unused($coverage, $failed) {
		if ($failed) {
			return false;
		}
		foreach (array('library', 'refs', 'content', 'meta', 'options', 'terms', 'theme') as $source) {
			if (empty($coverage[$source]) || $coverage[$source] !== 'ok') {
				return false;
			}
		}
		return true;
	}

	private static function public_coverage($coverage) {
		$out = array();
		foreach (array('library', 'refs', 'content', 'meta', 'options', 'terms', 'theme') as $source) {
			$out[$source] = isset($coverage[$source]) ? (string) $coverage[$source] : 'pending';
		}
		return $out;
	}

	public static function block_reason($attachment_id) {
		$attachment_id = (int) $attachment_id;
		$protected = array((int) get_option('site_icon'), (int) get_theme_mod('custom_logo'));
		if (in_array($attachment_id, $protected, true)) {
			return new WP_Error('aligera_protected', 'Esa imagen es el logo o el icono del sitio.');
		}
		$paths = Aligera_Files::attachment_paths($attachment_id);
		$shared = Aligera_Files::shared_block($attachment_id, $paths);
		if (is_wp_error($shared)) {
			return $shared;
		}
		$referenced = self::referenced_now($attachment_id, $paths);
		if ($referenced === null) {
			return new WP_Error('aligera_review', 'No se pudo confirmar si la foto está en uso. Queda pendiente de revisión.');
		}
		if ($referenced) {
			return new WP_Error('aligera_used', 'Esa foto está en uso ahora mismo.');
		}
		return true;
	}

	private static function referenced_now($id, $paths) {
		$started = microtime(true);
		$budget = 18;
		$tables = array(
			array('posts', 'ID', 'post_content', "post_type != 'attachment' AND post_status != 'auto-draft'"),
			array('postmeta', 'meta_id', 'meta_value', "meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_aligera_backup','_aligera_sidecars','_wp_attachment_backup_sizes')"),
			array('options', 'option_id', 'option_value', "LOCATE('_transient_', option_name) != 1 AND LOCATE('_site_transient_', option_name) != 1"),
			array('termmeta', 'meta_id', 'meta_value', '1=1'),
			array('term_taxonomy', 'term_taxonomy_id', 'description', "description != ''"),
		);
		foreach ($tables as $table) {
			$found = self::table_mentions($table[0], $table[1], $table[2], $table[3], $id, $paths, $started, $budget);
			if ($found !== false) {
				return $found;
			}
		}
		$files = self::theme_files();
		if ($files === false) {
			return null;
		}
		foreach ($files as $file) {
			if (microtime(true) - $started > $budget) {
				return null;
			}
			$text = is_readable($file) ? file_get_contents($file) : false;
			if ($text === false) {
				return null;
			}
			if (self::text_mentions($text, $id, $paths)) {
				return true;
			}
		}
		return false;
	}

	private static function table_mentions($table, $id_column, $value_column, $where, $id, $paths, $started, $budget) {
		global $wpdb;
		$cursor = 0;
		$like = '%' . $wpdb->esc_like((string) $id) . '%';
		$source = $wpdb->{$table};
		while (microtime(true) - $started <= $budget) {
			$sql = "SELECT {$id_column} AS cursor_id, {$value_column} AS value_text FROM {$source} WHERE {$id_column} > %d AND {$where} AND {$value_column} LIKE %s ORDER BY {$id_column} ASC LIMIT 30";
			$rows = $wpdb->get_results($wpdb->prepare($sql, $cursor, $like), ARRAY_A);
			if (!empty($wpdb->last_error) || !is_array($rows)) {
				return null;
			}
			if (!$rows) {
				foreach ($paths as $path) {
					$relative = Aligera_Files::relative($path);
					if ($relative === '') {
						continue;
					}
					$path_like = '%' . $wpdb->esc_like($relative) . '%';
					$path_rows = $wpdb->get_results($wpdb->prepare(
						"SELECT {$id_column} AS cursor_id, {$value_column} AS value_text FROM {$source} WHERE {$where} AND {$value_column} LIKE %s LIMIT 20",
						$path_like
					), ARRAY_A);
					if (!empty($wpdb->last_error) || !is_array($path_rows)) {
						return null;
					}
					foreach ($path_rows as $row) {
						if (self::text_mentions((string) $row['value_text'], $id, $paths)) {
							return true;
						}
					}
					if (count($path_rows) >= 20) {
						return null;
					}
				}
				return false;
			}
			foreach ($rows as $row) {
				$cursor = (int) $row['cursor_id'];
				if (self::text_mentions((string) $row['value_text'], $id, $paths)) {
					return true;
				}
			}
			if (count($rows) < 30) {
				$cursor = PHP_INT_MAX;
			}
		}
		return null;
	}

	private static function text_mentions($text, $id, $paths) {
		if (preg_match('/^\s*' . preg_quote((string) $id, '/') . '\s*$/', $text)) {
			return true;
		}
		$ids = Aligera_Formats::extract_attachment_ids($text);
		if (isset($ids[(int) $id])) {
			return true;
		}
		$found = Aligera_Formats::extract_upload_paths($text);
		foreach ($paths as $path) {
			$relative = Aligera_Files::relative($path);
			if ($relative !== '' && isset($found[$relative])) {
				return true;
			}
		}
		return false;
	}
}
