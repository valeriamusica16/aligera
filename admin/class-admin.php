<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Admin {
	public static function hooks() {
		add_action('admin_menu', array(__CLASS__, 'menu'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
		add_action('admin_init', array('Aligera_Settings', 'register'));
		add_filter('manage_upload_columns', array(__CLASS__, 'column_head'));
		add_action('manage_media_custom_column', array(__CLASS__, 'column_cell'), 10, 2);
		add_filter('attachment_fields_to_edit', array(__CLASS__, 'fields'), 10, 2);
		add_filter('plugin_action_links_' . plugin_basename(ALIGERA_FILE), array(__CLASS__, 'links'));
	}

	public static function links($links) {
		$url = admin_url('admin.php?page=aligera');
		array_unshift($links, '<a href="' . esc_url($url) . '">Abrir Aligera</a>');
		return $links;
	}

	public static function menu() {
		add_menu_page('Aligera', 'Aligera', 'manage_options', 'aligera', array(__CLASS__, 'page_dashboard'), 'dashicons-format-image', 58);
		add_submenu_page('aligera', 'Resumen', 'Resumen', 'manage_options', 'aligera', array(__CLASS__, 'page_dashboard'));
		add_submenu_page('aligera', 'Sin uso y repetidas', 'Sin uso y repetidas', 'manage_options', 'aligera-cleanup', array(__CLASS__, 'page_cleanup'));
		add_submenu_page('aligera', 'Ajustes', 'Ajustes', 'manage_options', 'aligera-settings', array(__CLASS__, 'page_settings'));
	}

	public static function assets($hook) {
		$pages = array(
			'toplevel_page_aligera',
			'aligera_page_aligera-cleanup',
			'aligera_page_aligera-settings',
			'upload.php',
			'post.php',
			'media.php',
		);
		if (!in_array($hook, $pages, true)) {
			return;
		}
		wp_enqueue_style('aligera-admin', ALIGERA_URL . 'admin/css/admin.css', array(), ALIGERA_VERSION);
		wp_enqueue_script('aligera-admin', ALIGERA_URL . 'admin/js/admin.js', array(), ALIGERA_VERSION, true);
		wp_localize_script('aligera-admin', 'AligeraAdmin', array(
			'ajax' => admin_url('admin-ajax.php'),
			'nonce' => wp_create_nonce('aligera_admin'),
		));
	}

	public static function page_dashboard() {
		if (!current_user_can('manage_options')) {
			return;
		}
		self::layout('dashboard', array(
			'stats' => Aligera_Stats::totals(),
			'pending' => Aligera_Stats::pending_count(),
			'support' => Aligera_Engine::support(),
			'total' => Aligera_Stats::image_count(),
		));
	}

	public static function page_cleanup() {
		if (!current_user_can('manage_options')) {
			return;
		}
		self::layout('cleanup', array(
			'quarantine' => Aligera_Quarantine::index(),
		));
	}

	public static function page_settings() {
		if (!current_user_can('manage_options')) {
			return;
		}
		self::layout('settings', array(
			'settings' => Aligera_Settings::get(),
			'sizes' => get_intermediate_image_sizes(),
			'saved' => !empty($_GET['settings-updated']),
		));
	}

	public static function column_head($columns) {
		$columns['aligera'] = 'Aligera';
		return $columns;
	}

	public static function column_cell($column, $post_id) {
		if ($column !== 'aligera') {
			return;
		}
		if (!wp_attachment_is_image($post_id)) {
			echo '—';
			return;
		}
		echo self::controls($post_id);
	}

	public static function fields($fields, $post) {
		if (!wp_attachment_is_image($post)) {
			return $fields;
		}
		$fields['aligera'] = array(
			'label' => 'Aligera',
			'input' => 'html',
			'html' => self::controls($post->ID),
		);
		return $fields;
	}

	public static function controls($attachment_id) {
		$attachment_id = (int) $attachment_id;
		$status = (string) get_post_meta($attachment_id, '_aligera_status', true);
		$note = (string) get_post_meta($attachment_id, '_aligera_note', true);
		$before = (int) get_post_meta($attachment_id, '_aligera_before_main', true);
		$after = (int) get_post_meta($attachment_id, '_aligera_after_main', true);
		$html = '<div class="aligera-cell">';
		if ($status === 'optimized') {
			$html .= '<strong>−' . esc_html((string) Aligera_Stats::percent($before, $after)) . '%</strong> ';
			$html .= esc_html(Aligera_Stats::format_bytes($before) . ' → ' . Aligera_Stats::format_bytes($after));
		} elseif ($status === 'skipped') {
			$html .= 'Omitida';
		} elseif ($status === 'error') {
			$html .= 'Error';
		} else {
			$html .= 'Pendiente';
		}
		if ($note !== '') {
			$html .= '<span class="aligera-note">' . esc_html($note) . '</span>';
		}
		$html .= '<span class="aligera-actions">';
		if ($status !== 'optimized') {
			$html .= '<button type="button" class="button button-small aligera-one" data-id="' . esc_attr((string) $attachment_id) . '">Optimizar</button>';
		}
		if (Aligera_Backup::has_backup($attachment_id)) {
			$html .= '<button type="button" class="button button-small aligera-restore" data-id="' . esc_attr((string) $attachment_id) . '">Restaurar original</button>';
		}
		$html .= '</span></div>';
		return $html;
	}

	private static function layout($view, $data) {
		echo '<div class="wrap aligera-app">';
		$file = ALIGERA_DIR . 'admin/views/' . $view . '.php';
		if (is_file($file)) {
			include $file;
		}
		echo '</div>';
	}
}
