<?php
if (!defined('ABSPATH')) {
	exit;
}
$settings = $data['settings'];
$levels = array(
	'smart' => array('Inteligente', 'Se ve igual y pesa mucho menos. Es la opción de la tienda.'),
	'soft' => array('Suave', 'Un poco más de fidelidad y un poco menos de ahorro.'),
	'strong' => array('Fuerte', 'Más ligera. Si te acercas mucho, se nota.'),
	'lossless' => array('Sin pérdida', 'Logos y gráficos casi intactos. Las fotos bajan poco de peso.'),
);
?>
<header class="aligera-head">
	<p class="aligera-kicker">Ajustes</p>
	<h1>Cómo aligera</h1>
	<p>El primer uso es solo de análisis. Enciende cada opción cuando quieras que empiece a cambiar archivos.</p>
</header>
<?php if (!empty($data['saved'])) : ?>
	<div class="notice notice-success is-dismissible"><p>Ajustes guardados. Nada cambia en las fotos ya subidas hasta que pulses «Optimizar las pendientes». Si activaste optimizar al subir, las próximas fotos lo usarán.</p></div>
<?php endif; ?>
<form method="post" action="options.php" class="aligera-panel">
	<?php settings_fields('aligera'); ?>
	<fieldset>
		<legend>Nivel</legend>
		<?php foreach ($levels as $value => $copy) : ?>
			<label class="aligera-choice">
				<input type="radio" name="aligera_settings[level]" value="<?php echo esc_attr($value); ?>" <?php checked($settings['level'], $value); ?>>
				<span>
					<strong><?php echo esc_html($copy[0]); ?></strong>
					<small><?php echo esc_html($copy[1]); ?></small>
				</span>
			</label>
		<?php endforeach; ?>
	</fieldset>
	<label class="aligera-field">
		<span>Ancho máximo</span>
		<input type="number" min="0" max="8000" step="10" name="aligera_settings[max_width]" value="<?php echo esc_attr((string) $settings['max_width']); ?>">
		<small>En píxeles. 1920 basta para la tienda. 0 no recorta el tamaño y solo comprime.</small>
	</label>
	<label class="aligera-check"><input type="checkbox" name="aligera_settings[webp]" value="1" <?php checked(!empty($settings['webp'])); ?>> Crear WebP</label>
	<label class="aligera-check"><input type="checkbox" name="aligera_settings[avif]" value="1" <?php checked(!empty($settings['avif'])); ?>> Crear AVIF</label>
	<label class="aligera-check"><input type="checkbox" name="aligera_settings[serve_nextgen]" value="1" <?php checked(!empty($settings['serve_nextgen'])); ?>> Servir WebP o AVIF a quien visita la tienda</label>
	<label class="aligera-check"><input type="checkbox" name="aligera_settings[on_upload]" value="1" <?php checked(!empty($settings['on_upload'])); ?>> Optimizar al subir</label>
	<label class="aligera-check"><input type="checkbox" name="aligera_settings[backup]" value="1" <?php checked(!empty($settings['backup'])); ?>> Guardar copia original para poder restaurar</label>
	<label class="aligera-check"><input type="checkbox" name="aligera_settings[strip_exif]" value="1" <?php checked(!empty($settings['strip_exif'])); ?>> Quitar datos EXIF (pesan y a veces llevan la ubicación)</label>
	<label class="aligera-check"><input type="checkbox" name="aligera_settings[thumbnails]" value="1" <?php checked(!empty($settings['thumbnails'])); ?>> Optimizar también las miniaturas</label>
	<?php if (!empty($data['sizes'])) : ?>
		<fieldset>
			<legend>Miniaturas que no quieres tocar</legend>
			<?php foreach ($data['sizes'] as $size) : ?>
				<label class="aligera-check">
					<input type="checkbox" name="aligera_settings[excluded_sizes][]" value="<?php echo esc_attr($size); ?>" <?php checked(in_array($size, $settings['excluded_sizes'], true)); ?>>
					<?php echo esc_html($size); ?>
				</label>
			<?php endforeach; ?>
		</fieldset>
	<?php endif; ?>
	<?php submit_button('Guardar ajustes'); ?>
</form>
<section class="aligera-panel">
	<h2>Copias originales</h2>
	<p>Ocupan espacio en el servidor y no se ven en la web. Si las borras, ya no podrás volver a la foto tal como se subió.</p>
	<button type="button" class="button" id="aligera-delete-backups">Borrar copias originales</button>
	<p id="aligera-backup-status" role="status"></p>
</section>
