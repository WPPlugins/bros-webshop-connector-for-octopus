<?php
/** @var string $help_topic */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$help_topic = isset( $help_topic ) ? sanitize_key( (string) $help_topic ) : '';
$preferred_language = \Bros\OctopusWooFree\Config\LanguagePreference::effective_key();
$language_options = \Bros\OctopusWooFree\Config\LanguagePreference::allowed();
$help_manual_filenames = array(
	'nl' => 'bros-connector-handleiding-nl.pdf',
	'fr' => 'bros-connector-handleiding-fr.pdf',
	'en' => 'bros-connector-handleiding-en.pdf',
	'de' => 'bros-connector-handleiding-de.pdf',
);
$help_manual_filename = isset( $help_manual_filenames[ $preferred_language ] ) ? $help_manual_filenames[ $preferred_language ] : $help_manual_filenames['nl'];
?>
<details class="bros-octopus-free-help-menu">
	<summary><?php echo esc_html__( 'Help', 'bros-webshop-connector-for-octopus' ); ?></summary>
	<div class="bros-octopus-free-help-menu__panel">
		<hr>
		<a id="bros-octopus-free-context-help-link" class="bros-octopus-free-help-menu__primary" data-base-url="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help&topic=' ) ); ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help&topic=' . rawurlencode( $help_topic ) ) ); ?>"><?php echo esc_html__( 'Help voor dit scherm', 'bros-webshop-connector-for-octopus' ); ?></a>
		<a class="bros-octopus-free-help-menu__pdf" href="<?php echo esc_url( BROS_OCTOPUS_FREE_URL . 'docs/' . $help_manual_filename ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Volledige handleiding (PDF)', 'bros-webshop-connector-for-octopus' ); ?> <small>PDF ↗</small></a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help#werking' ) ); ?>"><?php echo esc_html__( 'Hoe werkt de connector?', 'bros-webshop-connector-for-octopus' ); ?></a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help#faq' ) ); ?>"><?php echo esc_html__( 'FAQ', 'bros-webshop-connector-for-octopus' ); ?></a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help#problemen' ) ); ?>"><?php echo esc_html__( 'Problemen oplossen', 'bros-webshop-connector-for-octopus' ); ?></a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help#support' ) ); ?>"><?php echo esc_html__( 'Support', 'bros-webshop-connector-for-octopus' ); ?></a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help#versie' ) ); ?>"><?php echo esc_html__( 'Versie & updates', 'bros-webshop-connector-for-octopus' ); ?> <small><?php echo esc_html( 'v' . BROS_OCTOPUS_FREE_VERSION ); ?></small></a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help#privacy' ) ); ?>"><?php echo esc_html__( 'Privacy & beveiliging', 'bros-webshop-connector-for-octopus' ); ?></a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help#over' ) ); ?>"><?php echo esc_html__( 'Over B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></a>
	</div>
</details>
