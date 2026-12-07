<?php

if (!defined('ABSPATH')) {
	define('ABSPATH', __DIR__);
}

require dirname(__DIR__) . '/includes/class-formats.php';
require dirname(__DIR__) . '/includes/class-engine.php';
require dirname(__DIR__) . '/includes/class-scanner.php';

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

aligera_assert(
	'replace jpg with webp',
	Aligera_Formats::replace_extension('2021/07/foto.jpg', 'webp') === '2021/07/foto.webp'
);
aligera_assert(
	'keep query when replacing',
	Aligera_Formats::replace_extension('https://casagarrica.com/wp-content/uploads/2021/07/foto.jpg?v=2', 'avif') === 'https://casagarrica.com/wp-content/uploads/2021/07/foto.avif?v=2'
);
aligera_assert(
	'same extension returns empty',
	Aligera_Formats::replace_extension('foto.webp', 'webp') === ''
);
aligera_assert(
	'upload relative from cdn url',
	Aligera_Formats::upload_relative('https://cdn.ejemplo.com/wp-content/uploads/2024/01/jamon.jpg?x=1') === '2024/01/jamon.jpg'
);
aligera_assert(
	'reject traversal',
	Aligera_Formats::upload_relative('https://x.com/wp-content/uploads/2024/01/../../wp-config.php') === ''
);

$srcset = Aligera_Formats::map_srcset(
	'https://x.com/wp-content/uploads/2024/01/a.jpg 300w, https://x.com/wp-content/uploads/2024/01/a-grande.jpg 1024w',
	'webp',
	function ($url, $extension) {
		if (strpos($url, 'grande') !== false) {
			return '';
		}
		return Aligera_Formats::replace_extension($url, $extension);
	}
);
aligera_assert(
	'srcset drops missing sibling',
	$srcset === 'https://x.com/wp-content/uploads/2024/01/a.webp 300w'
);

$html = '<!-- wp:gallery {"ids":[12, 34]} --><img class="wp-image-12" src="https://casagarrica.com/wp-content/uploads/2021/07/caja.jpg">';
$ids = Aligera_Formats::extract_attachment_ids($html);
aligera_assert('id from class', !empty($ids[12]));
aligera_assert('id from gallery', !empty($ids[34]));
$paths = Aligera_Formats::extract_upload_paths($html);
aligera_assert('path from html', !empty($paths['2021/07/caja.jpg']));

$elementor = 'https:\\/\\/casagarrica.com\\/wp-content\\/uploads\\/2020\\/05\\/queso.png';
$elementor_paths = Aligera_Formats::extract_upload_paths($elementor);
aligera_assert('path from elementor', !empty($elementor_paths['2020/05/queso.png']));

$profile = Aligera_Engine::profile('smart', false);
aligera_assert('smart jpeg quality', $profile['jpeg'] === 82 && $profile['avif'] === 50);
$graphic = Aligera_Engine::profile('smart', true);
aligera_assert(
	'sidecar keeps the source name',
	Aligera_Formats::sidecar_path('2021/07/foto.jpg', 'webp') === '2021/07/foto.jpg.webp'
	&& Aligera_Formats::sidecar_path('2021/07/foto.png', 'webp') === '2021/07/foto.png.webp'
	&& Aligera_Formats::sidecar_path('2021/07/foto.webp', 'webp') === ''
);

$gallery = '[gallery ids="123,456"] {"id":89}';
$gallery_ids = Aligera_Formats::extract_attachment_ids($gallery);
aligera_assert('id from shortcode and json', !empty($gallery_ids[123]) && !empty($gallery_ids[456]) && !empty($gallery_ids[89]) && empty($gallery_ids[12]));

aligera_assert('incomplete scan offers nothing', Aligera_Scanner::can_offer_unused(array('library' => 'ok'), false) === false);
aligera_assert('failed scan offers nothing', Aligera_Scanner::can_offer_unused(array(
	'library' => 'ok',
	'refs' => 'ok',
	'content' => 'ok',
	'meta' => 'ok',
	'options' => 'ok',
	'terms' => 'ok',
	'theme' => 'error',
), true) === false);
aligera_assert('complete scan can offer unused', Aligera_Scanner::can_offer_unused(array(
	'library' => 'ok',
	'refs' => 'ok',
	'content' => 'ok',
	'meta' => 'ok',
	'options' => 'ok',
	'terms' => 'ok',
	'theme' => 'ok',
), false) === true);

$copy_dir = sys_get_temp_dir() . '/aligera-copy-' . getmypid();
mkdir($copy_dir);
file_put_contents($copy_dir . '/origen.txt', 'foto');
aligera_assert('verified copy rejects a missing folder', Aligera_Formats::verified_copy($copy_dir . '/origen.txt', $copy_dir . '/no-existe/destino.txt') === false);
$copied = Aligera_Formats::verified_copy($copy_dir . '/origen.txt', $copy_dir . '/destino.txt');
aligera_assert('verified copy matches the source', $copied === md5_file($copy_dir . '/origen.txt') && md5_file($copy_dir . '/destino.txt') === $copied);
unlink($copy_dir . '/origen.txt');
unlink($copy_dir . '/destino.txt');
rmdir($copy_dir);

aligera_assert('graphic stays lossless webp', !empty($graphic['lossless_webp']));

if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) {
	$dir = sys_get_temp_dir() . '/aligera-test-' . getmypid();
	mkdir($dir);
	$path = $dir . '/ruido.jpg';
	$image = imagecreatetruecolor(800, 600);
	for ($i = 0; $i < 6000; $i++) {
		$color = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
		imageline($image, mt_rand(0, 799), mt_rand(0, 599), mt_rand(0, 799), mt_rand(0, 599), $color);
	}
	imagejpeg($image, $path, 100);
	imagedestroy($image);
	$before = filesize($path);
	$result = Aligera_Engine::process($path, array(
		'level' => 'smart',
		'max_width' => 400,
		'resize' => true,
		'strip_exif' => true,
		'webp' => true,
		'avif' => true,
	));
	clearstatcache();
	$info = getimagesize($path);
	aligera_assert('engine has no error', $result['error'] === '');
	aligera_assert('width reduced to 400', $info && (int) $info[0] === 400);
	aligera_assert('jpeg is lighter', filesize($path) < $before);
	aligera_assert('jpeg still readable', $info && (int) $info[2] === IMAGETYPE_JPEG);
	if (function_exists('imagewebp')) {
		aligera_assert('webp sibling exists', is_file($dir . '/ruido.jpg.webp') && filesize($dir . '/ruido.jpg.webp') > 0);
		$webp = getimagesize($dir . '/ruido.jpg.webp');
		aligera_assert('webp is an image', $webp && (int) $webp[0] === 400);
	} else {
		echo "skip webp sibling (GD sin WebP)\n";
	}
	if (function_exists('imageavif')) {
		aligera_assert('avif sibling exists', is_file($dir . '/ruido.jpg.avif') && filesize($dir . '/ruido.jpg.avif') > 0);
	} else {
		echo "skip avif sibling (GD sin AVIF)\n";
	}
	echo "engine {$result['engine']}\n";

	$gd_path = $dir . '/ruido-gd.jpg';
	$gd_image = imagecreatetruecolor(640, 480);
	for ($i = 0; $i < 2500; $i++) {
		imageline($gd_image, mt_rand(0, 639), mt_rand(0, 479), mt_rand(0, 639), mt_rand(0, 479), imagecolorallocate($gd_image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
	}
	imagejpeg($gd_image, $gd_path, 100);
	imagedestroy($gd_image);
	$gd_before = filesize($gd_path);
	$gd_info = getimagesize($gd_path);
	$gd_method = new ReflectionMethod('Aligera_Engine', 'process_gd');
	$gd_method->setAccessible(true);
	$gd_result = $gd_method->invoke(null, $gd_path, array(
		'level' => 'smart',
		'max_width' => 320,
		'resize' => true,
		'strip_exif' => true,
		'webp' => true,
		'avif' => function_exists('imageavif'),
	), $gd_info);
	clearstatcache();
	$gd_after = getimagesize($gd_path);
	aligera_assert('gd engine has no error', $gd_result['error'] === '' && $gd_result['engine'] === 'gd');
	aligera_assert('gd width reduced to 320', $gd_after && (int) $gd_after[0] === 320);
	aligera_assert('gd jpeg is lighter', filesize($gd_path) < $gd_before);

	$png_path = $dir . '/logo.png';
	$png = imagecreatetruecolor(80, 80);
	imagealphablending($png, false);
	imagesavealpha($png, true);
	$transparent = imagecolorallocatealpha($png, 0, 0, 0, 127);
	imagefilledrectangle($png, 0, 0, 80, 80, $transparent);
	$red = imagecolorallocatealpha($png, 180, 40, 30, 0);
	imagefilledellipse($png, 40, 40, 36, 36, $red);
	imagepng($png, $png_path);
	imagedestroy($png);
	$png_result = Aligera_Engine::process($png_path, array(
		'level' => 'smart',
		'max_width' => 0,
		'resize' => false,
		'strip_exif' => true,
		'webp' => true,
		'avif' => true,
	));
	$png_check = imagecreatefrompng($png_path);
	$corner = imagecolorsforindex($png_check, imagecolorat($png_check, 1, 1));
	imagedestroy($png_check);
	aligera_assert('png has no error', $png_result['error'] === '');
	aligera_assert('png keeps transparency', isset($corner['alpha']) && (int) $corner['alpha'] === 127);

	$same_jpg = $dir . '/foto.jpg';
	$same_png = $dir . '/foto.png';
	$independent = $dir . '/foto.webp';
	copy($path, $same_jpg);
	$png_copy = imagecreatetruecolor(40, 40);
	imagepng($png_copy, $same_png);
	imagedestroy($png_copy);
	file_put_contents($independent, 'webp-ajeno');
	$independent_hash = md5_file($independent);
	$blocked = $dir . '/marca.jpg.webp';
	file_put_contents($blocked, 'no-tocar');
	copy($path, $dir . '/marca.jpg');
	Aligera_Engine::process($same_jpg, array('level' => 'smart', 'max_width' => 0, 'resize' => false, 'strip_exif' => true, 'webp' => true, 'avif' => false));
	Aligera_Engine::process($same_png, array('level' => 'smart', 'max_width' => 0, 'resize' => false, 'strip_exif' => true, 'webp' => true, 'avif' => false));
	Aligera_Engine::process($dir . '/marca.jpg', array('level' => 'smart', 'max_width' => 0, 'resize' => false, 'strip_exif' => true, 'webp' => true, 'avif' => false));
	clearstatcache();
	aligera_assert('jpg and png get different sidecars', is_file($dir . '/foto.jpg.webp') && is_file($dir . '/foto.png.webp'));
	aligera_assert('independent webp stays untouched', is_file($independent) && md5_file($independent) === $independent_hash);
	aligera_assert('foreign sidecar is not overwritten', is_file($blocked) && file_get_contents($blocked) === 'no-tocar');

	foreach (array($path, $dir . '/ruido.jpg.webp', $dir . '/ruido.jpg.avif', $gd_path, $dir . '/ruido-gd.jpg.webp', $dir . '/ruido-gd.jpg.avif', $png_path, $dir . '/logo.png.webp', $dir . '/logo.png.avif', $same_jpg, $same_png, $independent, $dir . '/foto.jpg.webp', $dir . '/foto.png.webp', $dir . '/marca.jpg', $blocked) as $file) {
		if (is_file($file)) {
			unlink($file);
		}
	}
	rmdir($dir);
} else {
	echo "skip engine (sin GD)\n";
	$failed++;
}

if ($failed > 0) {
	echo "{$failed} failed\n";
	exit(1);
}

echo "all passed\n";
exit(0);
