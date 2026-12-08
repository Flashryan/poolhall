<?php
/**
 * A background image per job sector, managed in WordPress.
 *
 * @package Poolhall\Integration
 */

declare(strict_types=1);

namespace Poolhall\Integration\Jobs;

/**
 * Poolhall Jobs → Sectors, with an image picker on each sector.
 *
 * Sectors arrive from Giig (its CustomIndustry field) on every sync. Staff
 * cannot usefully rename them here, since the next sync would put Giig's
 * name back, but they can give each one its own picture. Job pages and job
 * cards use that picture first and only fall back to the built-in stock
 * photos when a sector has none.
 */
final class SectorImages {

	public const META = 'poolhall_sector_image';
	private const NONCE = 'poolhall_sector_image_nonce';

	public function register(): void {
		$tax = JobPostType::TAX_SECTOR;
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
		add_filter( 'parent_file', array( $this, 'highlight_menu' ) );
		add_action( $tax . '_add_form_fields', array( $this, 'add_field' ) );
		add_action( $tax . '_edit_form_fields', array( $this, 'edit_field' ) );
		add_action( 'created_' . $tax, array( $this, 'save' ) );
		add_action( 'edited_' . $tax, array( $this, 'save' ) );
		add_filter( 'manage_edit-' . $tax . '_columns', array( $this, 'columns' ) );
		add_filter( 'manage_' . $tax . '_custom_column', array( $this, 'column' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/** Image URL for a sector name, or '' when that sector has no picture set. */
	public static function url_for( string $sector, string $size = 'full' ): string {
		if ( '' === trim( $sector ) ) {
			return '';
		}
		$term = get_term_by( 'name', $sector, JobPostType::TAX_SECTOR );
		if ( ! $term instanceof \WP_Term ) {
			return '';
		}
		$id  = (int) get_term_meta( $term->term_id, self::META, true );
		$url = $id > 0 ? wp_get_attachment_image_url( $id, $size ) : false;
		return is_string( $url ) ? $url : '';
	}

	public function menu(): void {
		add_submenu_page(
			'poolhall-jobs',
			__( 'Sectors', 'poolhall-integration' ),
			__( 'Sectors', 'poolhall-integration' ),
			'manage_options',
			'edit-tags.php?taxonomy=' . JobPostType::TAX_SECTOR . '&post_type=' . JobPostType::POST_TYPE
		);
	}

	public function highlight_menu( string $parent ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return ( $screen && JobPostType::TAX_SECTOR === $screen->taxonomy ) ? 'poolhall-jobs' : $parent;
	}

	public function add_field(): void {
		wp_nonce_field( self::NONCE, self::NONCE );
		echo '<div class="form-field"><label>' . esc_html__( 'Background image', 'poolhall-integration' ) . '</label>';
		$this->picker( 0 );
		echo '<p>' . esc_html__( 'Shown behind job pages and on job cards in this sector.', 'poolhall-integration' ) . '</p></div>';
	}

	public function edit_field( \WP_Term $term ): void {
		echo '<tr class="form-field"><th scope="row">' . esc_html__( 'Background image', 'poolhall-integration' ) . '</th><td>';
		wp_nonce_field( self::NONCE, self::NONCE );
		$this->picker( (int) get_term_meta( $term->term_id, self::META, true ) );
		echo '<p class="description">' . esc_html__( 'Shown behind job pages and on job cards in this sector. Use a wide landscape photo, at least 1600px across. The sector name itself comes from Giig and is reset on each sync.', 'poolhall-integration' ) . '</p></td></tr>';
	}

	public function save( int $term_id ): void {
		$nonce = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return;
		}
		$id = isset( $_POST[ self::META ] ) ? absint( $_POST[ self::META ] ) : 0;
		if ( $id > 0 && wp_attachment_is_image( $id ) ) {
			update_term_meta( $term_id, self::META, $id );
		} else {
			delete_term_meta( $term_id, self::META );
		}
	}

	/**
	 * @param array<string,string> $columns List table columns.
	 * @return array<string,string>
	 */
	public function columns( array $columns ): array {
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( 'name' === $key ) {
				$out['ph_image'] = __( 'Image', 'poolhall-integration' );
			}
			$out[ $key ] = $label;
		}
		unset( $out['description'], $out['slug'] );
		return $out;
	}

	/** @param mixed $content Existing cell content. */
	public function column( $content, string $column, int $term_id ): string {
		if ( 'ph_image' !== $column ) {
			return (string) $content;
		}
		$id = (int) get_term_meta( $term_id, self::META, true );
		return $id > 0 ? (string) wp_get_attachment_image( $id, array( 80, 45 ), false, array( 'style' => 'width:80px;height:45px;object-fit:cover;border-radius:3px' ) ) : '<span style="color:#8c8f94">' . esc_html__( 'Default photo', 'poolhall-integration' ) . '</span>';
	}

	public function assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'edit-tags.php', 'term.php' ), true ) || JobPostType::TAX_SECTOR !== ( get_current_screen()->taxonomy ?? '' ) ) {
			return;
		}
		wp_enqueue_media();
		wp_add_inline_script(
			'media-editor',
			"jQuery(function($){\$(document).on('click','.ph-sector-pick',function(e){e.preventDefault();var w=\$(this).closest('.ph-sector-img');var f=wp.media({title:'Sector background image',library:{type:'image'},multiple:false});f.on('select',function(){var a=f.state().get('selection').first().toJSON();w.find('input').val(a.id);w.find('.ph-sector-prev').html('<img src=\"'+(a.sizes&&a.sizes.medium?a.sizes.medium.url:a.url)+'\" style=\"max-width:320px;height:auto;display:block;margin-bottom:8px;border-radius:4px\">');w.find('.ph-sector-clear').show();});f.open();});\$(document).on('click','.ph-sector-clear',function(e){e.preventDefault();var w=\$(this).closest('.ph-sector-img');w.find('input').val('');w.find('.ph-sector-prev').empty();\$(this).hide();});\$(document).ajaxComplete(function(ev,x,s){if(s&&s.data&&String(s.data).indexOf('action=add-tag')>-1){\$('.ph-sector-img input').val('');\$('.ph-sector-prev').empty();\$('.ph-sector-clear').hide();}});});"
		);
	}

	private function picker( int $id ): void {
		$preview = $id > 0 ? wp_get_attachment_image( $id, 'medium', false, array( 'style' => 'max-width:320px;height:auto;display:block;margin-bottom:8px;border-radius:4px' ) ) : '';
		echo '<div class="ph-sector-img"><div class="ph-sector-prev">' . $preview . '</div>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core image markup.
			. '<input type="hidden" name="' . esc_attr( self::META ) . '" value="' . esc_attr( $id > 0 ? (string) $id : '' ) . '">'
			. '<button type="button" class="button ph-sector-pick">' . esc_html__( 'Choose image', 'poolhall-integration' ) . '</button> '
			. '<button type="button" class="button-link ph-sector-clear"' . ( $id > 0 ? '' : ' style="display:none"' ) . '>' . esc_html__( 'Remove', 'poolhall-integration' ) . '</button></div>';
	}
}
