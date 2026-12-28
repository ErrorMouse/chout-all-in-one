<?php
/**
 * Scroll Progress Bar.
 *
 * @package Chout_All_In_One
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Chout_AIO_Scroll_Progress_Bar' ) ) {
	class Chout_AIO_Scroll_Progress_Bar {
		public static function init() {
			add_action( 'wp_body_open', array( __CLASS__, 'render_bar_div' ) );
			add_action( 'wp_head', array( __CLASS__, 'render_css' ) );
			add_action( 'wp_footer', array( __CLASS__, 'render_js' ) );
		}

		public static function get_settings() {
			$defaults = array(
				'color'    => '#007bff',
				'height'   => '4',
				'position' => 'top',
			);
			$settings = get_option( 'chout_aio_scroll_progress_bar', $defaults );
			return wp_parse_args( $settings, $defaults );
		}

		public static function render_bar_div() {
			echo '<div id="chout-aio-progress-bar"></div>';
		}

		public static function render_css() {
			$settings = self::get_settings();
			$color    = sanitize_hex_color( $settings['color'] );
			$color    = $color ? $color : '#007bff';
			$height   = max( 1, min( 20, absint( $settings['height'] ) ) );
			$position = 'bottom' === $settings['position'] ? 'bottom: 0;' : 'top: 0;';
			
			$css = '
			<style>
				#chout-aio-progress-bar {
					position: fixed;
					' . $position . '
					left: 0;
					width: 0%;
					height: ' . $height . 'px;
					background-color: ' . $color . ';
					z-index: 99999;
				}
			';
			
			if ( 'top' === $settings['position'] ) {
				$css .= '
				@media (min-width: 783px) {
					.admin-bar #chout-aio-progress-bar {
						top: 32px;
					}
				}
				@media (max-width: 782px) {
					.admin-bar #chout-aio-progress-bar {
						top: 46px;
					}
				}';
			}
			$css .= '</style>';
			
			echo $css; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		public static function render_js() {
			?>
			<script>
				document.addEventListener("DOMContentLoaded", function() {
					var progressBar = document.getElementById("chout-aio-progress-bar");
					if (!progressBar) return;
					
					window.addEventListener("scroll", function() {
						var scrollTop = document.documentElement.scrollTop || document.body.scrollTop;
						var scrollHeight = document.documentElement.scrollHeight || document.body.scrollHeight;
						var clientHeight = document.documentElement.clientHeight || document.body.clientHeight;
						var scrollable = scrollHeight - clientHeight;
						var scrolled = scrollable > 0 ? Math.min(100, Math.max(0, (scrollTop / scrollable) * 100)) : 0;
						progressBar.style.width = scrolled + "%";
					}, { passive: true });
				});
			</script>
			<?php
		}

		public static function settings_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to access this page.', 'chout-all-in-one' ) );
			}

			$saved          = false;
			$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

			if ( 'POST' === $request_method && isset( $_POST['chout_aio_spb_nonce'] ) ) {
				check_admin_referer( 'chout_aio_spb', 'chout_aio_spb_nonce' );

				$raw_color  = isset( $_POST['spb_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['spb_color'] ) ) : '';
				$raw_height = isset( $_POST['spb_height'] ) ? absint( wp_unslash( $_POST['spb_height'] ) ) : 4;

				$settings = array(
					'color'    => $raw_color ? $raw_color : '#007bff',
					'height'   => max( 1, min( 20, $raw_height ) ),
					'position' => isset( $_POST['spb_position'] ) && 'bottom' === sanitize_text_field( wp_unslash( $_POST['spb_position'] ) ) ? 'bottom' : 'top',
				);

				update_option( 'chout_aio_scroll_progress_bar', $settings, false );
				$saved = true;
			}

			$settings = self::get_settings();
			?>

			<div class="chout-background-effect"></div>

			<div id="chout-aio-scroll-progress-bar" class="chout-all-in-one">
				<div class="caio-wrap">
					<h1>Scroll Progress Bar</h1>

					<div id="chout-donate">
						<span class="author">
							By 
							<a href="https://profiles.wordpress.org/nmtnguyen56/" target="_blank" rel="noopener noreferrer">
								Chout
							</a>
						</span>
						<span class="donate">
							<?php chout_caio_donate_link_html(); ?>
						</span>
					</div>

					<?php if ( $saved ) : ?>
						<div id="caio-toast-notification" class="caio-toast show">
							<?php esc_html_e( 'Changes saved.', 'chout-all-in-one' ); ?>
						</div>
						<script>
							setTimeout(function(){
								var toast = document.getElementById("caio-toast-notification");
								if(toast) { toast.className = toast.className.replace("show", ""); }
							}, 3000);
						</script>
					<?php endif; ?>
					
					<form method="post" action="">
						<?php wp_nonce_field( 'chout_aio_spb', 'chout_aio_spb_nonce' ); ?>

						<div class="caio-card">
							<div style="display: flex; align-items: center; gap: 15px; max-width: 100%; margin-bottom: 20px;">
								<div style="flex: 1 1 120px; max-width: 100%;">
									<label for="spb_color"><strong><?php esc_html_e( 'Bar Color', 'chout-all-in-one' ); ?></strong></label>
								</div>
								<div>
									<input type="color" name="spb_color" id="spb_color" value="<?php echo esc_attr( $settings['color'] ); ?>">
								</div>
							</div>

							<div style="display: flex; align-items: center; gap: 15px; max-width: 100%; margin-bottom: 20px;">
								<div style="flex: 1 1 120px; max-width: 100%;">
									<label for="spb_height"><strong><?php esc_html_e( 'Bar Height (px)', 'chout-all-in-one' ); ?></strong></label>
								</div>
								<div class="caio-number-stepper">
									<input type="number" name="spb_height" id="spb_height" class="small-text" min="1" max="20" step="1" value="<?php echo esc_attr( $settings['height'] ); ?>">
									<div class="caio-stepper-btns" aria-hidden="true">
										<button type="button" class="caio-step-btn caio-step-up" tabindex="-1">
											<svg viewBox="0 0 10 6" width="9" height="6" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.5 4.5L5 1.5L8.5 4.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
										</button>
										<button type="button" class="caio-step-btn caio-step-down" tabindex="-1">
											<svg viewBox="0 0 10 6" width="9" height="6" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.5 1.5L5 4.5L8.5 1.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
										</button>
									</div>
								</div>
							</div>

							<div style="display: flex; align-items: center; gap: 15px; max-width: 100%; margin-bottom: 20px;">
								<div style="flex: 1 1 120px; max-width: 100%;">
									<label for="spb_position"><strong><?php esc_html_e( 'Position', 'chout-all-in-one' ); ?></strong></label>
								</div>
								<div>
									<select name="spb_position" id="spb_position">
										<option value="top" <?php selected( $settings['position'], 'top' ); ?>><?php esc_html_e( 'Top', 'chout-all-in-one' ); ?></option>
										<option value="bottom" <?php selected( $settings['position'], 'bottom' ); ?>><?php esc_html_e( 'Bottom', 'chout-all-in-one' ); ?></option>
									</select>
								</div>
							</div>
						</div>

						<p style="margin-top: 40px; text-align:center;"><?php submit_button( __( 'Save Changes', 'chout-all-in-one' ), 'primary', 'submit', false ); ?></p>
					</form>
				</div>
			</div>
			<?php
		}
	}
}
