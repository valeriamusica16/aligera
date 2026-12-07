<?php

if (!defined('ABSPATH')) {
	define('ABSPATH', __DIR__);
}

$GLOBALS['aligera_uploads'] = sys_get_temp_dir() . '/aligera-guards-' . getmypid();
$GLOBALS['aligera_meta'] = array();

function wp_normalize_path($path) {
	$path = str_replace('\\', '/', (string) $path);
	$path = preg_replace('|(?<=.)/+|', '/', $path);
	if ($path[0] === '/') {
		$path = '/' . ltrim($path, '/');
	}
	return $path;
}

function wp_mkdir_p($target) {
	return is_dir($target) || mkdir($target, 0777, true);
}

function wp_upload_dir() {
	return array('basedir' => $GLOBALS['aligera_uploads'], 'error' => false);
}

function get_option($key, $default = false) {
	return $default;
}

function get_post_meta($id, $key, $single = false) {
	if (!isset($GLOBALS['aligera_meta'][$id][$key])) {
		return '';
	}
	return $GLOBALS['aligera_meta'][$id][$key];
}

function update_post_meta($id, $key, $value) {
	$GLOBALS['aligera_meta'][$id][$key] = $value;
	return true;
}

function delete_post_meta($id, $key) {
	unset($GLOBALS['aligera_meta'][$id][$key]);
	return true;
}

function wp_get_attachment_metadata($id) {
	$metadata = get_post_meta($id, '_wp_attachment_metadata', true);
	return is_array($metadata) ? $metadata : false;
}

function get_attached_file($id) {
	$relative = get_post_meta($id, '_wp_attached_file', true);
	if (!is_string($relative) || $relative === '') {
		return '';
	}
	return rtrim($GLOBALS['aligera_uploads'], '/') . '/' . ltrim($relative, '/');
}

function wp_update_attachment_metadata($id, $data) {
	return update_post_meta($id, '_wp_attachment_metadata', $data);
}

function maybe_unserialize($data) {
	if (!is_string($data)) {
		return $data;
	}
	$result = @unserialize($data);
	if ($result === false && $data !== 'b:0;') {
		return $data;
	}
	return $result;
}

class WP_Error {
	private $code;
	private $message;

	public function __construct($code, $message) {
		$this->code = $code;
		$this->message = $message;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}
}

function is_wp_error($thing) {
	return $thing instanceof WP_Error;
}

if (!defined('ARRAY_A')) {
	define('ARRAY_A', 'ARRAY_A');
}

class Aligera_Test_Db {
	public $last_error = '';
	public $postmeta = 'wp_postmeta';
	public $attached = array();
	public $metadata_rows = array();
	public $fail = '';

	public function esc_like($text) {
		return addcslashes((string) $text, '_%\\');
	}

	public function prepare($query, ...$args) {
		return array('query' => $query, 'args' => $args);
	}

	public function get_col($prepared) {
		if ($this->fail === 'main') {
			$this->last_error = 'fallo';
			return null;
		}
		$relative = $prepared['args'][0];
		$id = (int) $prepared['args'][1];
		$out = array();
		foreach (isset($this->attached[$relative]) ? $this->attached[$relative] : array() as $other) {
			if ((int) $other !== $id) {
				$out[] = (int) $other;
			}
		}
		return $out;
	}

	public function get_results($prepared, $mode = null) {
		if ($this->fail === 'meta') {
			$this->last_error = 'fallo';
			return null;
		}
		if ($this->fail === 'many') {
			return array_fill(0, 21, array('post_id' => 50, 'meta_value' => 'x'));
		}
		return $this->metadata_rows;
	}
}

require dirname(__DIR__) . '/includes/class-formats.php';
require dirname(__DIR__) . '/includes/class-files.php';
require dirname(__DIR__) . '/includes/class-settings.php';
require dirname(__DIR__) . '/includes/class-backup.php';
require dirname(__DIR__) . '/includes/class-locks.php';

if (getenv('ALIGERA_LOCK_CHILD')) {
	$GLOBALS['aligera_uploads'] = getenv('ALIGERA_UPLOADS');
	$ticket = Aligera_Locks::acquire((int) getenv('ALIGERA_LOCK_ID'), array(getenv('ALIGERA_LOCK_PATH')));
	if (is_wp_error($ticket)) {
		file_put_contents(getenv('ALIGERA_LOCK_STATUS'), 'fail ' . $ticket->get_error_code());
		exit(1);
	}
	file_put_contents(getenv('ALIGERA_LOCK_STATUS'), 'held');
	$deadline = time() + 20;
	while (time() < $deadline && !is_file(getenv('ALIGERA_LOCK_RELEASE'))) {
		usleep(100000);
	}
	Aligera_Locks::release($ticket);
	exit(0);
}

$GLOBALS['wpdb'] = new Aligera_Test_Db();
$failed = 0;

function aligera_assert($label, $condition) {
	global $failed;
	if ($condition) {
		echo "ok  {$label}\n";
		return;
	}
	$failed++;
	echo "FAIL {$label}\n";
}

function aligera_reset_tree($dir) {
	if (!is_dir($dir)) {
		return;
	}
	$items = scandir($dir);
	foreach ($items as $item) {
		if ($item === '.' || $item === '..') {
			continue;
		}
		$path = $dir . '/' . $item;
		if (is_dir($path)) {
			aligera_reset_tree($path);
			@rmdir($path);
		} else {
			@unlink($path);
		}
	}
}

$uploads = $GLOBALS['aligera_uploads'];
aligera_reset_tree($uploads);
@rmdir($uploads);
mkdir($uploads . '/2024/01', 0777, true);
$main = $uploads . '/2024/01/foto.jpg';
$thumb = $uploads . '/2024/01/foto-150x150.jpg';
file_put_contents($main, 'original-principal');
update_post_meta(7, '_wp_attached_file', '2024/01/foto.jpg');
update_post_meta(7, '_wp_attachment_metadata', array(
	'file' => '2024/01/foto.jpg',
	'sizes' => array('thumbnail' => array('file' => 'foto-150x150.jpg')),
));
update_post_meta(7, '_aligera_status', 'optimized');

$first = Aligera_Backup::ensure(7, array($main));
aligera_assert('first backup is complete', $first === true);
$record = get_post_meta(7, '_aligera_backup', true);
$original_hash = md5('original-principal');
aligera_assert('backup keeps the original hash', is_array($record) && $record[0]['hash'] === $original_hash && count($record) === 1);

file_put_contents($main, 'comprimida');
file_put_contents($thumb, 'miniatura-nueva');
$second = Aligera_Backup::ensure(7, array($main, $thumb));
$record = get_post_meta(7, '_aligera_backup', true);
$main_backup = '';
$thumb_backup = '';
foreach ($record as $item) {
	if ($item['source'] === '2024/01/foto.jpg') {
		$main_backup = $item['hash'];
	}
	if ($item['source'] === '2024/01/foto-150x150.jpg') {
		$thumb_backup = $item['hash'];
	}
}
aligera_assert('later thumbnail is added', $second === true && $thumb_backup === md5('miniatura-nueva'));
aligera_assert('later thumbnail does not replace the original', $main_backup === $original_hash && file_get_contents($main) === 'comprimida');

$blocked_copy = Aligera_Files::absolute('aligera-backup/7/foto-300x300.jpg');
mkdir($blocked_copy, 0777, true);
file_put_contents($uploads . '/2024/01/foto-300x300.jpg', 'otra-mini');
$third = Aligera_Backup::ensure(7, array($main, $thumb, $uploads . '/2024/01/foto-300x300.jpg'));
aligera_assert('a failed extra copy keeps the previous backup', is_wp_error($third) && count(get_post_meta(7, '_aligera_backup', true)) === 2);
aligera_assert('a failed extra copy leaves the photo untouched', file_get_contents($main) === 'comprimida' && file_get_contents($thumb) === 'miniatura-nueva');
rmdir($blocked_copy);
unlink($uploads . '/2024/01/foto-300x300.jpg');

$GLOBALS['wpdb']->attached['2024/01/foto.jpg'] = array(99);
$occupied = Aligera_Backup::restore_files(7);
aligera_assert('restore stops when another attachment owns the path', is_wp_error($occupied) && $occupied->get_error_code() === 'aligera_restore');
aligera_assert('occupied restore does not change files or the backup', file_get_contents($main) === 'comprimida' && file_get_contents($thumb) === 'miniatura-nueva' && get_post_meta(7, '_aligera_backup', true)[0]['hash'] === $original_hash && get_post_meta(7, '_aligera_status', true) === 'optimized');
$GLOBALS['wpdb']->attached = array();

$GLOBALS['wpdb']->metadata_rows = array(array(
	'post_id' => 44,
	'meta_value' => serialize(array(
		'file' => '2024/01/caja.jpg',
		'sizes' => array('thumbnail' => array('file' => 'foto-150x150.jpg')),
	)),
));
$shared_thumb = Aligera_Backup::restore_files(7);
aligera_assert('restore stops when another image uses the thumbnail path', is_wp_error($shared_thumb));
aligera_assert('shared thumbnail stays as it was', file_get_contents($thumb) === 'miniatura-nueva' && get_post_meta(7, '_aligera_status', true) === 'optimized');
$GLOBALS['wpdb']->metadata_rows = array();

$GLOBALS['wpdb']->fail = 'main';
$query_fail = Aligera_Backup::restore_files(7);
aligera_assert('a query error does not restore', is_wp_error($query_fail) && file_get_contents($main) === 'comprimida');
$GLOBALS['wpdb']->fail = '';
$GLOBALS['wpdb']->last_error = '';

$GLOBALS['wpdb']->fail = 'many';
$too_many = Aligera_Backup::restore_files(7);
aligera_assert('too many path matches do not restore', is_wp_error($too_many) && file_get_contents($main) === 'comprimida');
$GLOBALS['wpdb']->fail = '';

update_post_meta(7, '_wp_attached_file', '2024/01/otra.jpg');
update_post_meta(7, '_wp_attachment_metadata', array('file' => '2024/01/otra.jpg'));
file_put_contents($main, 'archivo-ajeno');
$foreign = Aligera_Backup::restore_files(7);
aligera_assert('restore stops when a different file occupies the old path', is_wp_error($foreign) && file_get_contents($main) === 'archivo-ajeno');
update_post_meta(7, '_wp_attached_file', '2024/01/foto.jpg');
update_post_meta(7, '_wp_attachment_metadata', array(
	'file' => '2024/01/foto.jpg',
	'sizes' => array('thumbnail' => array('file' => 'foto-150x150.jpg')),
));
file_put_contents($main, 'comprimida');

$restored = Aligera_Backup::restore_files(7);
aligera_assert('restore returns both files', $restored === true && file_get_contents($main) === 'original-principal' && file_get_contents($thumb) === 'miniatura-nueva');

$status = $uploads . '/lock-status.txt';
$release = $uploads . '/lock-release';
$child_env = array(
	'ALIGERA_LOCK_CHILD' => '1',
	'ALIGERA_UPLOADS' => $uploads,
	'ALIGERA_LOCK_ID' => '8',
	'ALIGERA_LOCK_PATH' => $main,
	'ALIGERA_LOCK_STATUS' => $status,
	'ALIGERA_LOCK_RELEASE' => $release,
);
$process = proc_open(array(PHP_BINARY, __FILE__), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $child_env);
$deadline = time() + 15;
$held = false;
while ($process && time() < $deadline) {
	if (is_file($status) && trim(file_get_contents($status)) === 'held') {
		$held = true;
		break;
	}
	usleep(100000);
}
$busy = $held ? Aligera_Locks::acquire(8, array($main)) : null;
aligera_assert('a second process cannot write the same photo', $held && is_wp_error($busy) && $busy->get_error_code() === 'aligera_busy' && file_get_contents($main) === 'original-principal');
file_put_contents($release, '1');
if (is_resource($process)) {
	proc_close($process);
}
$free = Aligera_Locks::acquire(8, array($main));
aligera_assert('the photo can be locked again after the other process finishes', is_array($free) && !empty($free['token']));
$nested = Aligera_Locks::acquire(8, array($main));
aligera_assert('the same process can reenter its own lock', is_array($nested));
Aligera_Locks::release($nested);
Aligera_Locks::release($free);

aligera_reset_tree($uploads);
@rmdir($uploads);

if ($failed > 0) {
	echo "{$failed} failed\n";
	exit(1);
}

echo "all passed\n";
exit(0);
