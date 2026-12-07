<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Ajax {
	public static function hooks() {
		add_action('wp_ajax_aligera_pending', array(__CLASS__, 'pending'));
		add_action('wp_ajax_aligera_optimize', array(__CLASS__, 'optimize'));
		add_action('wp_ajax_aligera_restore', array(__CLASS__, 'restore'));
		add_action('wp_ajax_aligera_scan', array(__CLASS__, 'scan'));
		add_action('wp_ajax_aligera_discard', array(__CLASS__, 'discard'));
		add_action('wp_ajax_aligera_quarantine_restore', array(__CLASS__, 'quarantine_restore'));
		add_action('wp_ajax_aligera_quarantine_purge', array(__CLASS__, 'quarantine_purge'));
		add_action('wp_ajax_aligera_delete_backups', array(__CLASS__, 'delete_backups'));
	}

	public static function pending() {
		self::guard();
		$force = !empty($_POST['force']);
		wp_send_json_success(array('ids' => Aligera_Stats::ids($force)));
	}

	public static function optimize() {
		self::guard();
		$id = isset($_POST['id']) ? absint($_POST['id']) : 0;
		$force = !empty($_POST['force']);
		$result = Aligera_Optimizer::optimize($id, null, $force, true);
		if (is_wp_error($result)) {
			wp_send_json_error(array(
				'id' => $id,
				'message' => $result->get_error_message(),
			));
		}
		unset($result['metadata']);
		wp_send_json_success($result);
	}

	public static function restore() {
		self::guard();
		$id = isset($_POST['id']) ? absint($_POST['id']) : 0;
		$result = Aligera_Backup::restore_files($id);
		if (is_wp_error($result)) {
			wp_send_json_error(array('message' => $result->get_error_message()));
		}
		if (!$result) {
			wp_send_json_error(array('message' => 'No hay copia original de esa foto.'));
		}
		wp_send_json_success(array('id' => $id));
	}

	public static function scan() {
		self::guard();
		$cursor = isset($_POST['cursor']) ? sanitize_text_field(wp_unslash($_POST['cursor'])) : '';
		$result = Aligera_Scanner::step($cursor);
		if (is_wp_error($result)) {
			wp_send_json_error(array('message' => $result->get_error_message()));
		}
		wp_send_json_success($result);
	}

	public static function discard() {
		self::guard();
		$raw = isset($_POST['ids']) ? (string) wp_unslash($_POST['ids']) : '';
		$raw = preg_replace('/[^0-9,]/', '', $raw);
		$ids = array_slice(array_values(array_filter(array_map('absint', explode(',', $raw)))), 0, 30);
		$done = array();
		$errors = array();
		foreach ($ids as $id) {
			$result = Aligera_Quarantine::hold($id);
			if (is_wp_error($result)) {
				$errors[] = $result->get_error_message();
				continue;
			}
			$done[] = (int) $result;
		}
		wp_send_json_success(array('done' => $done, 'errors' => $errors));
	}

	public static function quarantine_restore() {
		self::guard();
		$id = isset($_POST['id']) ? absint($_POST['id']) : 0;
		$result = Aligera_Quarantine::restore($id);
		if (is_wp_error($result)) {
			wp_send_json_error(array('message' => $result->get_error_message()));
		}
		wp_send_json_success(array('id' => (int) $result));
	}

	public static function quarantine_purge() {
		self::guard();
		$id = isset($_POST['id']) ? absint($_POST['id']) : 0;
		$result = Aligera_Quarantine::purge($id);
		if (is_wp_error($result)) {
			wp_send_json_error(array('message' => $result->get_error_message()));
		}
		wp_send_json_success(array('id' => $id));
	}

	public static function delete_backups() {
		self::guard();
		Aligera_Backup::delete_all();
		wp_send_json_success(array('message' => 'Copias originales borradas.'));
	}

	private static function guard() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => 'No tienes permiso.'), 403);
		}
		check_ajax_referer('aligera_admin', 'nonce');
	}
}
