<?php

if (!defined('ABSPATH')) {
	exit;
}

class Aligera_Engine {
	public static function is_supported_mime($mime) {
		return in_array($mime, array('image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'), true);
	}

	public static function support() {
		$formats = array();
		if (class_exists('Imagick')) {
			$formats = array_map('strtolower', Imagick::queryFormats());
		}
		return array(
			'imagick' => class_exists('Imagick'),
			'gd' => function_exists('imagecreatetruecolor'),
			'webp' => in_array('webp', $formats, true) || function_exists('imagewebp'),
			'avif' => in_array('avif', $formats, true) || function_exists('imageavif'),
			'jpeg' => in_array('jpeg', $formats, true) || in_array('jpg', $formats, true) || function_exists('imagejpeg'),
		);
	}

	public static function gif_is_animated($path) {
		$handle = fopen($path, 'rb');
		if (!$handle) {
			return false;
		}
		$data = fread($handle, 8 * 1024 * 1024);
		fclose($handle);
		if (!is_string($data) || $data === '') {
			return false;
		}
		return preg_match_all("/\x00\x21\xF9\x04/", $data, $matches) > 1;
	}

	public static function process($path, $options) {
		$options = self::options($options);
		$result = self::blank();
		if (!is_file($path) || !is_readable($path) || !is_writable($path)) {
			$result['error'] = 'No se puede escribir la imagen.';
			return $result;
		}
		$info = getimagesize($path);
		if (!$info) {
			$result['error'] = 'No se pudo leer la imagen.';
			return $result;
		}
		if (self::imagick_supports($info)) {
			$result = self::process_imagick($path, $options, $info);
			if ($result['error'] === '' || !empty($result['skipped'])) {
				return $result;
			}
		}
		if (self::gd_supports($info)) {
			return self::process_gd($path, $options, $info);
		}
		$result['error'] = 'Este servidor no puede editar este formato.';
		return $result;
	}

	public static function profile($level, $graphic) {
		if ($graphic) {
			return array('jpeg' => 90, 'webp' => 100, 'avif' => 62, 'lossless_webp' => true);
		}
		if ($level === 'soft') {
			return array('jpeg' => 88, 'webp' => 86, 'avif' => 58, 'lossless_webp' => false);
		}
		if ($level === 'strong') {
			return array('jpeg' => 74, 'webp' => 72, 'avif' => 42, 'lossless_webp' => false);
		}
		if ($level === 'lossless') {
			return array('jpeg' => 95, 'webp' => 100, 'avif' => 68, 'lossless_webp' => true);
		}
		return array('jpeg' => 82, 'webp' => 80, 'avif' => 50, 'lossless_webp' => false);
	}

	private static function options($options) {
		if (!is_array($options)) {
			$options = array();
		}
		return array(
			'level' => isset($options['level']) ? (string) $options['level'] : 'smart',
			'max_width' => isset($options['max_width']) ? (int) $options['max_width'] : 0,
			'resize' => !empty($options['resize']),
			'strip_exif' => !isset($options['strip_exif']) || !empty($options['strip_exif']),
			'webp' => !isset($options['webp']) || !empty($options['webp']),
			'avif' => !isset($options['avif']) || !empty($options['avif']),
			'owned_sidecars' => isset($options['owned_sidecars']) && is_array($options['owned_sidecars']) ? $options['owned_sidecars'] : array(),
		);
	}

	private static function blank() {
		return array(
			'bytes_before' => 0,
			'bytes_after' => 0,
			'webp_bytes' => 0,
			'avif_bytes' => 0,
			'width' => 0,
			'height' => 0,
			'resized' => false,
			'skipped' => false,
			'note' => '',
			'error' => '',
			'engine' => '',
			'created_sidecars' => array(),
		);
	}

	private static function formats() {
		static $formats = null;
		if ($formats === null) {
			$formats = class_exists('Imagick') ? array_map('strtolower', Imagick::queryFormats()) : array();
		}
		return $formats;
	}

	private static function imagick_supports($info) {
		if (!class_exists('Imagick') || !is_array($info)) {
			return false;
		}
		$map = array(
			IMAGETYPE_JPEG => array('jpeg', 'jpg'),
			IMAGETYPE_PNG => array('png'),
			IMAGETYPE_GIF => array('gif'),
			IMAGETYPE_WEBP => array('webp'),
			IMAGETYPE_AVIF => array('avif'),
		);
		if (!isset($map[$info[2]])) {
			return false;
		}
		foreach ($map[$info[2]] as $name) {
			if (in_array($name, self::formats(), true)) {
				return true;
			}
		}
		return false;
	}

	private static function gd_supports($info) {
		if (!function_exists('imagecreatetruecolor') || !is_array($info)) {
			return false;
		}
		$map = array(
			IMAGETYPE_JPEG => 'imagecreatefromjpeg',
			IMAGETYPE_PNG => 'imagecreatefrompng',
			IMAGETYPE_GIF => 'imagecreatefromgif',
			IMAGETYPE_WEBP => 'imagecreatefromwebp',
			IMAGETYPE_AVIF => 'imagecreatefromavif',
		);
		return isset($map[$info[2]]) && function_exists($map[$info[2]]);
	}

	private static function process_imagick($path, $options, $info) {
		$result = self::blank();
		$result['engine'] = 'imagick';
		$result['bytes_before'] = (int) filesize($path);
		$result['bytes_after'] = $result['bytes_before'];
		$result['width'] = (int) $info[0];
		$result['height'] = (int) $info[1];
		if ($info[2] === IMAGETYPE_GIF && self::gif_is_animated($path)) {
			$result['skipped'] = true;
			$result['note'] = 'GIF animado';
			return $result;
		}
		$max_width = (int) $options['max_width'];
		$allow_resize = !empty($options['resize']) && $max_width >= 320 && $info[0] > $max_width;
		try {
			if (defined('Imagick::RESOURCETYPE_MEMORY')) {
				Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 268435456);
				Imagick::setResourceLimit(Imagick::RESOURCETYPE_MAP, 536870912);
			}
			$image = new Imagick();
			if ($allow_resize && $info[2] === IMAGETYPE_JPEG && $info[0] > ($max_width * 2)) {
				$image->setOption('jpeg:size', (string) ($max_width * 2) . 'x');
			}
			$image->readImage($path);
			if ($image->getNumberImages() > 1) {
				$image->clear();
				$result['skipped'] = true;
				$result['note'] = 'Animación';
				return $result;
			}
			if (method_exists($image, 'autoOrient')) {
				$image->autoOrient();
			} elseif (method_exists($image, 'autoOrientImage')) {
				$image->autoOrientImage();
			}
			$width = $image->getImageWidth();
			$height = $image->getImageHeight();
			$resized = false;
			if ($allow_resize && $width > $max_width) {
				$target_height = (int) max(1, round($height * ($max_width / $width)));
				if (defined('Imagick::FILTER_LANCZOS')) {
					$filter = Imagick::FILTER_LANCZOS;
				} elseif (defined('Imagick::FILTER_LANCZOS2')) {
					$filter = Imagick::FILTER_LANCZOS2;
				} else {
					$filter = 22;
				}
				$image->resizeImage($max_width, $target_height, $filter, 1);
				if (method_exists($image, 'unsharpMaskImage')) {
					$image->unsharpMaskImage(0, 0.5, 0.5, 0.05);
				}
				$width = $image->getImageWidth();
				$height = $image->getImageHeight();
				$resized = true;
			}
			$graphic = false;
			if ($info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_GIF) {
				$colors = (int) $image->getImageColors();
				$graphic = $colors > 0 && $colors <= 256;
			}
			$profile = self::profile($options['level'], $graphic);
			if (!empty($options['strip_exif'])) {
				$icc = $image->getImageProfiles('icc', true);
				$image->stripImage();
				if (!empty($icc['icc'])) {
					$image->profileImage('icc', $icc['icc']);
				}
			}
			if ($image->getImageDepth() > 8) {
				$image->setImageDepth(8);
			}
			self::imagick_primary_format($image, $info[2], $profile);
			$bytes_after = self::replace_if_better($path, self::write_temp($image, $path), $resized, $result['bytes_before']);
			$result['bytes_after'] = $bytes_after;
			$result['width'] = $width;
			$result['height'] = $height;
			$result['resized'] = $resized;
			if (!empty($options['webp']) && $info[2] !== IMAGETYPE_WEBP) {
				$result['webp_bytes'] = self::imagick_sidecar($image, $path, 'webp', $profile, $result['bytes_before'], $bytes_after, $options, $result['created_sidecars']);
			}
			if (!empty($options['avif']) && $info[2] !== IMAGETYPE_AVIF) {
				$result['avif_bytes'] = self::imagick_sidecar($image, $path, 'avif', $profile, $result['bytes_before'], $bytes_after, $options, $result['created_sidecars']);
			}
			$image->clear();
		} catch (Exception $exception) {
			$tmp = $path . '.aligera.tmp';
			if (is_file($tmp)) {
				unlink($tmp);
			}
			$result['error'] = 'No se pudo optimizar con Imagick.';
		}
		return $result;
	}

	private static function imagick_primary_format($image, $type, $profile) {
		if ($type === IMAGETYPE_JPEG) {
			if ($image->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
				$image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
			}
			$image->setImageFormat('jpeg');
			$image->setImageCompression(Imagick::COMPRESSION_JPEG);
			$image->setImageCompressionQuality((int) $profile['jpeg']);
			$image->setInterlaceScheme(Imagick::INTERLACE_JPEG);
			$image->setSamplingFactors(array('2x2', '1x1', '1x1'));
			return;
		}
		if ($type === IMAGETYPE_PNG) {
			$image->setImageFormat('png');
			$image->setOption('png:compression-level', '9');
			return;
		}
		if ($type === IMAGETYPE_WEBP) {
			$image->setImageFormat('webp');
			if (!empty($profile['lossless_webp'])) {
				$image->setOption('webp:lossless', 'true');
				$image->setImageCompressionQuality(100);
				return;
			}
			$image->setOption('webp:lossless', 'false');
			$image->setImageCompressionQuality((int) $profile['webp']);
			return;
		}
		if ($type === IMAGETYPE_AVIF) {
			$image->setImageFormat('avif');
			$image->setImageCompressionQuality((int) $profile['avif']);
			return;
		}
		$image->setImageFormat('gif');
	}

	private static function write_temp($image, $path) {
		$tmp = $path . '.aligera.tmp';
		$image->writeImage($tmp);
		return $tmp;
	}

	private static function imagick_sidecar($image, $path, $format, $profile, $before, $after, $options, &$created) {
		$target = self::sidecar_target($path, $format, $options);
		if ($target === '') {
			return 0;
		}
		$tmp = $target . '.aligera.tmp';
		try {
			$copy = clone $image;
			$copy->setImageFormat($format);
			if ($format === 'webp') {
				if (!empty($profile['lossless_webp'])) {
					$copy->setOption('webp:lossless', 'true');
					$copy->setImageCompressionQuality(100);
				} else {
					$copy->setOption('webp:lossless', 'false');
					$copy->setImageCompressionQuality((int) $profile['webp']);
				}
			} else {
				$copy->setOption('heic:speed', '6');
				$copy->setImageCompressionQuality((int) $profile['avif']);
			}
			$copy->writeImage($tmp);
			$copy->clear();
		} catch (Exception $exception) {
			if (is_file($tmp)) {
				unlink($tmp);
			}
			return self::existing_sidecar($target, $before, $after, $options);
		}
		return self::finish_sidecar($target, $tmp, $before, $after, $options, $created);
	}

	private static function process_gd($path, $options, $info) {
		$result = self::blank();
		$result['engine'] = 'gd';
		$result['bytes_before'] = (int) filesize($path);
		$result['bytes_after'] = $result['bytes_before'];
		$result['width'] = (int) $info[0];
		$result['height'] = (int) $info[1];
		if ($info[2] === IMAGETYPE_GIF && self::gif_is_animated($path)) {
			$result['skipped'] = true;
			$result['note'] = 'GIF animado';
			return $result;
		}
		$image = self::gd_load($path, $info[2]);
		if (!$image) {
			$result['error'] = 'No se pudo abrir la imagen.';
			return $result;
		}
		$image = self::gd_orient($image, $path, $info[2]);
		$width = imagesx($image);
		$height = imagesy($image);
		$alpha = $info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_GIF || $info[2] === IMAGETYPE_WEBP || $info[2] === IMAGETYPE_AVIF;
		if ($alpha && function_exists('imagepalettetotruecolor')) {
			imagepalettetotruecolor($image);
			imagealphablending($image, false);
			imagesavealpha($image, true);
		}
		$graphic = ($info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_GIF) && self::gd_is_graphic($image, $width, $height);
		$max_width = (int) $options['max_width'];
		$resized = false;
		if (!empty($options['resize']) && $max_width >= 320 && $width > $max_width) {
			$target_height = (int) max(1, round($height * ($max_width / $width)));
			$canvas = self::gd_canvas($max_width, $target_height, $alpha);
			imagecopyresampled($canvas, $image, 0, 0, 0, 0, $max_width, $target_height, $width, $height);
			imagedestroy($image);
			$image = $canvas;
			$width = $max_width;
			$height = $target_height;
			$resized = true;
		}
		$profile = self::profile($options['level'], $graphic);
		$tmp = $path . '.aligera.tmp';
		$written = self::gd_write($image, $tmp, $info[2], $profile);
		if (!$written) {
			imagedestroy($image);
			if (is_file($tmp)) {
				unlink($tmp);
			}
			$result['error'] = 'No se pudo guardar la imagen.';
			return $result;
		}
		$bytes_after = self::replace_if_better($path, $tmp, $resized, $result['bytes_before']);
		$result['bytes_after'] = $bytes_after;
		$result['width'] = $width;
		$result['height'] = $height;
		$result['resized'] = $resized;
		if (!empty($options['webp']) && $info[2] !== IMAGETYPE_WEBP && function_exists('imagewebp')) {
			$result['webp_bytes'] = self::gd_sidecar($image, $path, 'webp', $profile, $result['bytes_before'], $bytes_after, $options, $result['created_sidecars']);
		}
		if (!empty($options['avif']) && $info[2] !== IMAGETYPE_AVIF && function_exists('imageavif')) {
			$result['avif_bytes'] = self::gd_sidecar($image, $path, 'avif', $profile, $result['bytes_before'], $bytes_after, $options, $result['created_sidecars']);
		}
		imagedestroy($image);
		return $result;
	}

	private static function gd_load($path, $type) {
		if ($type === IMAGETYPE_JPEG) {
			return imagecreatefromjpeg($path);
		}
		if ($type === IMAGETYPE_PNG) {
			return imagecreatefrompng($path);
		}
		if ($type === IMAGETYPE_GIF) {
			return imagecreatefromgif($path);
		}
		if ($type === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) {
			return imagecreatefromwebp($path);
		}
		if ($type === IMAGETYPE_AVIF && function_exists('imagecreatefromavif')) {
			return imagecreatefromavif($path);
		}
		return false;
	}

	private static function gd_orient($image, $path, $type) {
		if ($type !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) {
			return $image;
		}
		$exif = @exif_read_data($path);
		if (!is_array($exif) || empty($exif['Orientation'])) {
			return $image;
		}
		$angle = 0;
		if ((int) $exif['Orientation'] === 3) {
			$angle = 180;
		} elseif ((int) $exif['Orientation'] === 6) {
			$angle = -90;
		} elseif ((int) $exif['Orientation'] === 8) {
			$angle = 90;
		}
		if ($angle === 0) {
			return $image;
		}
		$rotated = imagerotate($image, $angle, 0);
		if ($rotated) {
			imagedestroy($image);
			return $rotated;
		}
		return $image;
	}

	private static function gd_is_graphic($image, $width, $height) {
		$colors = array();
		$step_x = max(1, (int) floor($width / 40));
		$step_y = max(1, (int) floor($height / 40));
		for ($y = 0; $y < $height; $y += $step_y) {
			for ($x = 0; $x < $width; $x += $step_x) {
				$colors[imagecolorat($image, $x, $y)] = true;
				if (count($colors) > 256) {
					return false;
				}
			}
		}
		return count($colors) <= 256;
	}

	private static function gd_canvas($width, $height, $alpha) {
		$canvas = imagecreatetruecolor($width, $height);
		if ($alpha) {
			imagealphablending($canvas, false);
			imagesavealpha($canvas, true);
			$transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
			imagefilledrectangle($canvas, 0, 0, $width, $height, $transparent);
		}
		return $canvas;
	}

	private static function gd_write($image, $path, $type, $profile) {
		if ($type === IMAGETYPE_JPEG) {
			imageinterlace($image, true);
			return imagejpeg($image, $path, (int) $profile['jpeg']);
		}
		if ($type === IMAGETYPE_PNG) {
			imagealphablending($image, false);
			imagesavealpha($image, true);
			return imagepng($image, $path, 9);
		}
		if ($type === IMAGETYPE_WEBP && function_exists('imagewebp')) {
			$quality = !empty($profile['lossless_webp']) && defined('IMG_WEBP_LOSSLESS') ? IMG_WEBP_LOSSLESS : (int) $profile['webp'];
			return imagewebp($image, $path, $quality);
		}
		if ($type === IMAGETYPE_AVIF && function_exists('imageavif')) {
			return imageavif($image, $path, (int) $profile['avif']);
		}
		if ($type === IMAGETYPE_GIF) {
			return imagegif($image, $path);
		}
		return false;
	}

	private static function gd_sidecar($image, $path, $format, $profile, $before, $after, $options, &$created) {
		$target = self::sidecar_target($path, $format, $options);
		if ($target === '') {
			return 0;
		}
		$tmp = $target . '.aligera.tmp';
		if ($format === 'webp') {
			$quality = !empty($profile['lossless_webp']) && defined('IMG_WEBP_LOSSLESS') ? IMG_WEBP_LOSSLESS : (int) $profile['webp'];
			$written = imagewebp($image, $tmp, $quality);
		} else {
			$written = imageavif($image, $tmp, (int) $profile['avif']);
		}
		if (!$written) {
			if (is_file($tmp)) {
				unlink($tmp);
			}
			return self::existing_sidecar($target, $before, $after, $options);
		}
		return self::finish_sidecar($target, $tmp, $before, $after, $options, $created);
	}

	private static function sidecar_target($path, $format, $options) {
		$target = Aligera_Formats::sidecar_path($path, $format);
		if ($target === '') {
			return '';
		}
		if (!is_file($target)) {
			return $target;
		}
		$owned = isset($options['owned_sidecars']) && is_array($options['owned_sidecars']) ? $options['owned_sidecars'] : array();
		return in_array($target, $owned, true) ? $target : '';
	}

	private static function finish_sidecar($target, $tmp, $before, $after, $options, &$created) {
		$bytes = self::keep_sidecar($target, $tmp, $before, $after, $options);
		if ($bytes > 0 && is_file($target)) {
			$created[] = $target;
		}
		return $bytes;
	}

	private static function replace_if_better($path, $tmp, $resized, $before) {
		clearstatcache(true, $tmp);
		if (!is_file($tmp) || filesize($tmp) < 1) {
			if (is_file($tmp)) {
				unlink($tmp);
			}
			return (int) $before;
		}
		$new_size = (int) filesize($tmp);
		if (!$resized && $new_size >= (int) $before) {
			unlink($tmp);
			return (int) $before;
		}
		$old = $path . '.aligera-old';
		if (!rename($path, $old)) {
			unlink($tmp);
			return (int) $before;
		}
		if (!rename($tmp, $path)) {
			rename($old, $path);
			return (int) filesize($path);
		}
		unlink($old);
		clearstatcache(true, $path);
		return (int) filesize($path);
	}

	private static function keep_sidecar($target, $tmp, $before, $after, $options) {
		clearstatcache(true, $tmp);
		$size = is_file($tmp) ? (int) filesize($tmp) : 0;
		$limit = min((int) $before, (int) $after);
		if ($limit < 1) {
			$limit = (int) $before;
		}
		if ($size < 1 || $size >= $limit) {
			if (is_file($tmp)) {
				unlink($tmp);
			}
			return self::existing_sidecar($target, $before, $after, $options);
		}
		if (is_file($target) && !in_array($target, isset($options['owned_sidecars']) ? $options['owned_sidecars'] : array(), true)) {
			unlink($tmp);
			return 0;
		}
		if (is_file($target)) {
			unlink($target);
		}
		if (!rename($tmp, $target)) {
			if (is_file($tmp)) {
				unlink($tmp);
			}
			return 0;
		}
		return $size;
	}

	private static function existing_sidecar($target, $before, $after, $options) {
		$owned = isset($options['owned_sidecars']) && is_array($options['owned_sidecars']) ? $options['owned_sidecars'] : array();
		if (!is_file($target) || !in_array($target, $owned, true)) {
			return 0;
		}
		$size = (int) filesize($target);
		$limit = min((int) $before, (int) $after);
		if ($limit < 1) {
			$limit = (int) $before;
		}
		return $size < $limit ? $size : 0;
	}
}
