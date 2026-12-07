<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Plugin {
	public static function init() {
		Aligera_Quarantine::register_status();
		Aligera_Optimizer::hooks();
		Aligera_Delivery::hooks();
		if (is_admin()) {
			Aligera_Admin::hooks();
			Aligera_Ajax::hooks();
		}
	}

	public static function activate() {
		Aligera_Files::protect(Aligera_Backup::root());
		Aligera_Files::protect(Aligera_Quarantine::root());
		if (get_option(Aligera_Settings::OPTION, null) === null) {
			add_option(Aligera_Settings::OPTION, Aligera_Settings::defaults());
		}
	}
}
