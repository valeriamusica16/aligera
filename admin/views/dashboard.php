<?php
if (!defined('ABSPATH')) {
	exit;
}
$stats = $data['stats'];
$support = $data['support'];
$saved = max(0, (int) $stats['before_main'] - (int) $stats['after_main']);
$percent = Aligera_Stats::percent($stats['before_main'], $stats['after_main']);
?>
<header class="aligera-head">
	<p class="aligera-kicker">Optimización de imágenes</p>
	<h1>Aligera</h1>
	<p>Las fotos se ven igual y pesan menos. Al instalar, Aligera solo analiza: la compresión, WebP, AVIF y el cambio en la tienda se encienden en Ajustes.</p>
</header>
<ul class="aligera-pills">
	<li><?php echo $support['imagick'] ? 'Imagick activo' : 'Imagick no está'; ?></li>
	<li><?php echo $support['gd'] ? 'GD de respaldo' : 'GD no está'; ?></li>
	<li><?php echo $support['webp'] ? 'WebP listo' : 'WebP no está'; ?></li>
	<li><?php echo $support['avif'] ? 'AVIF listo' : 'AVIF no está: se usará WebP'; ?></li>
</ul>
<section class="aligera-stats">
	<article>
		<p>Menos peso al cargar</p>
		<strong><?php echo esc_html(Aligera_Stats::format_bytes($saved)); ?></strong>
		<span><?php echo esc_html((string) $percent); ?>% en las fotos principales</span>
	</article>
	<article>
		<p>Imágenes listas</p>
		<strong><?php echo esc_html(number_format_i18n((int) $stats['images'])); ?></strong>
		<span>de <?php echo esc_html(number_format_i18n((int) $data['total'])); ?> en la biblioteca</span>
	</article>
	<article>
		<p>Pendientes</p>
		<strong><?php echo esc_html(number_format_i18n((int) $data['pending'])); ?></strong>
		<span>incluyendo miniaturas, el ahorro es <?php echo esc_html(Aligera_Stats::format_bytes(max(0, (int) $stats['before_all'] - (int) $stats['after_all']))); ?></span>
	</article>
</section>
<section class="aligera-panel">
	<div class="aligera-row">
		<button type="button" class="button button-primary button-hero" id="aligera-run" <?php disabled((int) $data['pending'] < 1); ?>>Optimizar las pendientes</button>
		<button type="button" class="button button-hero" id="aligera-rerun">Volver a optimizar todas</button>
		<button type="button" class="button button-hero" id="aligera-stop" hidden>Detener</button>
	</div>
	<div class="aligera-progress" hidden id="aligera-progress">
		<div class="aligera-bar"><span id="aligera-bar"></span></div>
		<p id="aligera-status" role="status"></p>
	</div>
	<ul class="aligera-log" id="aligera-log"></ul>
</section>
<?php if (!$support['jpeg']) : ?>
	<p class="aligera-warn">Este servidor no puede editar JPEG. Pide a tu hosting que active Imagick o GD.</p>
<?php endif; ?>
