<?php
/**
 * @package gf-code-chest
 * @copyright Copyright (c) 2022, Gravity Wiz, LLC
 * @author Gravity Wiz <support@gravitywiz.com>
 * @license GPLv2
 * @link https://github.com/gravitywiz/gf-code-chest
 */
defined( 'ABSPATH' ) || die();

/**
 * Loads a form's Code Chest custom JS/CSS when the form's entries are displayed
 * via a GravityView View (directory/list view and single entry view).
 *
 * Code Chest normally outputs its custom code through the Gravity Forms render
 * pipeline (`gform_register_init_scripts` and `gform_form_after_open`), which
 * only fires when a form is actually rendered. A View displays entries without
 * rendering the form, so this class mirrors GravityView's own custom code
 * output strategy to load the form's code in that context as well.
 *
 * GravityView contexts that render a real form (Edit Entry and the embedded
 * Gravity Forms field/widget) already load the custom code through the normal
 * Gravity Forms pipeline and are deduplicated here.
 */
class GWiz_GF_Code_Chest_GravityView {

	/**
	 * @var GWiz_GF_Code_Chest
	 */
	protected $addon;

	/**
	 * CSS that has already been output, keyed by dedup key.
	 *
	 * @var array
	 */
	protected $processed_css = array();

	/**
	 * Form IDs whose JS has already been output in a View context.
	 *
	 * @var array
	 */
	protected $processed_js = array();

	/**
	 * @param GWiz_GF_Code_Chest $addon The Code Chest add-on instance.
	 */
	public function __construct( $addon ) {
		$this->addon = $addon;

		/**
		 * Mirror GravityView's own two-pass strategy (wp_enqueue_scripts @ 20 and
		 * wp_print_footer_scripts @ 1) but run after it so Views detected late
		 * (shortcodes, blocks, widgets) are included and GravityView's script
		 * handles are already registered. WordPress prints late styles and footer
		 * scripts at wp_print_footer_scripts @ 10, so priority 3 output still prints.
		 */
		add_action( 'wp_enqueue_scripts', array( $this, 'output_view_styles' ), 30 );
		add_action( 'wp_print_footer_scripts', array( $this, 'output_view_styles' ), 3 );
		add_action( 'wp_print_footer_scripts', array( $this, 'output_view_scripts' ), 3 );
	}

	/**
	 * Get all GravityView Views detected on the current page.
	 *
	 * @return \GV\View[]
	 */
	public function get_views() {
		$data = GravityView_frontend::getInstance()->getGvOutputData();

		if ( ! $data instanceof GravityView_View_Data || ! $data->views instanceof \GV\View_Collection ) {
			return array();
		}

		return $data->views->all();
	}

	/**
	 * Get the primary form connected to a View.
	 *
	 * Joined forms (Multiple Forms extension) are intentionally not included;
	 * GravityView's own custom code placeholders behave the same way.
	 *
	 * @param \GV\View $view The View.
	 *
	 * @return array|false The form object or false if the View has no form.
	 */
	protected function get_view_form( $view ) {
		$form_id = $view->form ? $view->form->ID : null;

		if ( ! $form_id ) {
			return false;
		}

		return GFAPI::get_form( $form_id );
	}

	/**
	 * Whether Code Chest should load custom code for the given View.
	 *
	 * @param \GV\View $view The View.
	 * @param array    $form The form object connected to the View.
	 *
	 * @return bool
	 */
	protected function is_enabled_for_view( $view, $form ) {
		/**
		 * Filters whether Code Chest custom JS/CSS should load when a form's
		 * entries are displayed via a GravityView View.
		 *
		 * @param bool     $enabled Whether to load the form's custom code for this View. Default true.
		 * @param \GV\View $view    The View being rendered.
		 * @param array    $form    The form object connected to the View.
		 */
		return (bool) apply_filters( 'gwiz_gf_code_chest_gravityview_enabled', true, $view, $form );
	}

	/**
	 * Output custom CSS for each detected View.
	 *
	 * Runs on both wp_enqueue_scripts (head; no flash of unstyled content for
	 * Views known early) and wp_print_footer_scripts (catches Views discovered
	 * during the_content).
	 */
	public function output_view_styles() {
		foreach ( $this->get_views() as $view ) {
			$form = $this->get_view_form( $view );

			if ( ! $form || ! $this->is_enabled_for_view( $view, $form ) ) {
				continue;
			}

			$custom_css = $this->addon->get_prepared_css( $form );

			if ( empty( $custom_css ) ) {
				continue;
			}

			$is_scoped = $this->addon->is_css_scoped_to_form( $form['id'] );

			/**
			 * Scoped CSS differs per View so dedup per View/form pair. Unscoped
			 * CSS is identical for every View of the form so dedup per form.
			 */
			$key = $is_scoped ? "view-{$view->ID}-form-{$form['id']}" : "form-{$form['id']}";

			if ( isset( $this->processed_css[ $key ] ) ) {
				continue;
			}

			$this->processed_css[ $key ] = true;

			if ( $is_scoped ) {
				$custom_css = $this->addon->prefix_css_selectors( $custom_css, '.gv-container-' . $view->ID );
			}

			/**
			 * Register a src-less handle so the inline style always prints
			 * regardless of which GravityView handles are registered. Styles
			 * enqueued during the footer pass are printed by print_late_styles().
			 */
			$handle = 'gf-code-chest-gv-' . $key;
			wp_register_style( $handle, false, array(), GWIZ_GF_CODE_CHEST_VERSION );
			wp_enqueue_style( $handle );
			wp_add_inline_style( $handle, $custom_css );
		}
	}

	/**
	 * Output custom JS for each detected View.
	 *
	 * Footer-only: at wp_print_footer_scripts we can reliably tell whether the
	 * form itself was rendered on the page (in which case the Gravity Forms
	 * init script pipeline has already output the custom JS and we must not
	 * repeat it).
	 */
	public function output_view_scripts() {
		foreach ( $this->get_views() as $view ) {
			$form = $this->get_view_form( $view );

			if ( ! $form || ! $this->is_enabled_for_view( $view, $form ) ) {
				continue;
			}

			if ( ! $this->addon->is_applicable_form( $form ) ) {
				continue;
			}

			if ( isset( $this->processed_js[ $form['id'] ] ) ) {
				continue;
			}

			/**
			 * If the form rendered on this page (GravityView Edit Entry, an
			 * embedded Gravity Forms field/widget, or the form shortcode on the
			 * same page), the custom JS already runs via gform_post_render.
			 */
			if ( class_exists( 'GFFormDisplay', false ) && ! empty( rgar( GFFormDisplay::$init_scripts, $form['id'] ) ) ) {
				continue;
			}

			$this->processed_js[ $form['id'] ] = true;

			/**
			 * There is no gform_post_render event in a View-only context, so run
			 * on DOM ready instead. Fire the gfcc_deferred action afterwards for
			 * parity with the form render pipeline; window.gform may not exist on
			 * a page without a rendered form, so guard it.
			 */
			$script  = 'jQuery( function( $ ) { ' . $this->addon->get_prepared_js( $form ) . "\n";
			$script .= 'if ( window.gform ) { window.gform.doAction( \'gfcc_deferred\', ' . (int) $form['id'] . ' ); }';
			$script .= " } );\n";

			/**
			 * gravityview-fe-view is enqueued by GravityView whenever a View is
			 * on the page and always before this callback. Attaching to it
			 * guarantees jQuery loads first and prints in the footer alongside
			 * GravityView's own custom code.
			 */
			wp_add_inline_script( 'gravityview-fe-view', $script, 'after' );
		}
	}
}
