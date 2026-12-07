<?php
if (!defined('ABSPATH')) {
	exit;
}
$quarantine = $data['quarantine'];
?>
<header class="aligera-head">
	<p class="aligera-kicker">Limpieza</p>
	<h1>Fotos sin uso y repetidas</h1>
	<p>Busca fotos repetidas y referencias en páginas, productos, borradores, revisiones, opciones, categorías y el tema. Si la búsqueda no cubre todas las fuentes, no ofrece nada para apartar. Apartar conserva la misma ficha y la misma dirección. Devolver las deja otra vez en su sitio.</p>
</header>
<section class="aligera-panel">
	<button type="button" class="button button-primary button-hero" id="aligera-scan">Buscar fotos</button>
	<p id="aligera-scan-status" role="status"></p>
</section>
<section class="aligera-panel" id="aligera-unused-panel" hidden>
	<div class="aligera-row">
		<h2>Sin uso</h2>
		<button type="button" class="button" id="aligera-unused-all">Seleccionar todas</button>
		<button type="button" class="button button-primary" id="aligera-unused-go">Mover a la papelera</button>
	</div>
	<div class="aligera-grid" id="aligera-unused"></div>
</section>
<section class="aligera-panel" id="aligera-duplicate-panel" hidden>
	<h2>Repetidas</h2>
	<p>En cada grupo se propone conservar una. Si una copia está en uso, no se puede marcar. Dos copias en uso se quedan las dos.</p>
	<div id="aligera-duplicates"></div>
</section>
<section class="aligera-panel">
	<h2>Papelera de Aligera</h2>
	<p>Estas fotos siguen siendo la misma ficha, ocultas de la biblioteca. Devolverlas recupera sus archivos y su dirección. Borrarlas del todo las elimina para siempre.</p>
	<?php if (!$quarantine) : ?>
		<p class="aligera-empty">La papelera está vacía.</p>
	<?php else : ?>
		<ul class="aligera-quarantine">
			<?php foreach ($quarantine as $item) : ?>
				<li>
					<div>
						<strong><?php echo esc_html($item['title']); ?></strong>
						<span><?php echo esc_html(Aligera_Stats::format_bytes($item['bytes'])); ?> · <?php echo esc_html(mysql2date('d/m/Y', $item['date'])); ?></span>
					</div>
					<span class="aligera-actions">
						<button type="button" class="button aligera-back" data-id="<?php echo esc_attr((string) $item['id']); ?>">Devolver</button>
						<button type="button" class="button aligera-purge" data-id="<?php echo esc_attr((string) $item['id']); ?>">Borrar del todo</button>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>
