<?php
defined('ABSPATH') || exit;

/* Settings › veeqa: connect with a site key, see the delivery status, disconnect. */

function veeqa_admin_menu(): void {
	add_options_page('veeqa', 'veeqa', 'manage_options', 'veeqa', 'veeqa_render_settings_page');
}

function veeqa_settings_page_url(): string {
	return admin_url('options-general.php?page=veeqa');
}

/** vq_live_ + first 4 + •••••••••••• + last 4, the form veeqa shows too. */
function veeqa_mask_key(string $key): string {
	if (strlen($key) < 16) return '';
	$secret = substr($key, strlen('vq_live_'));
	return 'vq_live_' . substr($secret, 0, 4) . '••••••••••••' . substr($secret, -4);
}

function veeqa_admin_set_notice(string $type, string $message): void {
	set_transient('veeqa_notice_' . get_current_user_id(), ['type' => $type, 'message' => $message], 60);
}

function veeqa_admin_take_notice(): ?array {
	$name   = 'veeqa_notice_' . get_current_user_id();
	$notice = get_transient($name);
	if (!is_array($notice)) return null;
	delete_transient($name);
	return $notice;
}

function veeqa_format_time($timestamp): string {
	if (!is_int($timestamp)) return __('never', 'veeqa');
	return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
}

function veeqa_render_settings_page(): void {
	if (!current_user_can('manage_options')) return;

	$settings = veeqa_settings();
	$count    = veeqa_blocks()['count'];
	$notice   = veeqa_admin_take_notice();
	?>
	<div class="wrap">
		<h1><?php echo esc_html__('veeqa', 'veeqa'); ?></h1>
		<?php if ($notice) : ?>
			<div class="notice notice-<?php echo esc_attr($notice['type'] === 'error' ? 'error' : 'success'); ?> is-dismissible">
				<p><?php echo esc_html((string) $notice['message']); ?></p>
			</div>
		<?php endif; ?>

		<p><?php echo esc_html__('veeqa prepares structured data (JSON-LD) for selected pages of this site. The plugin prints it on exactly those pages and switches off the JSON-LD of Yoast SEO, Rank Math and WooCommerce there, so search engines and AI assistants see one consistent description. All other pages stay unchanged.', 'veeqa'); ?></p>

		<?php if ($settings['connected']) : ?>
			<h2><?php echo esc_html__('Status', 'veeqa'); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><?php echo esc_html__('Connection', 'veeqa'); ?></th>
					<td><?php echo esc_html__('Connected', 'veeqa'); ?> (<code><?php echo esc_html(veeqa_mask_key($settings['key'])); ?></code>)</td></tr>
				<tr><th scope="row"><?php echo esc_html__('Last fetch', 'veeqa'); ?></th>
					<td><?php echo esc_html(veeqa_format_time($settings['last_fetch'])); ?></td></tr>
				<tr><th scope="row"><?php echo esc_html__('Pages with veeqa JSON-LD', 'veeqa'); ?></th>
					<td><?php echo esc_html(number_format_i18n($count)); ?></td></tr>
				<tr><th scope="row"><?php echo esc_html__('Last error', 'veeqa'); ?></th>
					<td><?php echo esc_html(is_string($settings['last_error']) ? $settings['last_error'] : __('none', 'veeqa')); ?></td></tr>
			</table>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="veeqa_disconnect">
				<?php wp_nonce_field('veeqa_disconnect'); ?>
				<?php submit_button(__('Disconnect', 'veeqa'), 'secondary'); ?>
			</form>
		<?php else : ?>
			<?php if (is_string($settings['last_error'])) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html($settings['last_error']); ?></p></div>
			<?php endif; ?>
			<h2><?php echo esc_html__('Connect', 'veeqa'); ?></h2>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="veeqa_connect">
				<?php wp_nonce_field('veeqa_connect'); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="veeqa_key"><?php echo esc_html__('Site key', 'veeqa'); ?></label></th>
						<td>
							<input type="password" id="veeqa_key" name="veeqa_key" class="regular-text" autocomplete="off" spellcheck="false" placeholder="vq_live_…">
							<p class="description"><?php echo esc_html__('You find the site key in veeqa under Technical Actions.', 'veeqa'); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(__('Connect', 'veeqa')); ?>
			</form>
		<?php endif; ?>
	</div>
	<?php
}

function veeqa_admin_guard(string $nonce_action): void {
	if (!current_user_can('manage_options')) {
		wp_die(esc_html__('You are not allowed to change the veeqa settings.', 'veeqa'), '', ['response' => 403]);
	}
	check_admin_referer($nonce_action);
}

function veeqa_handle_connect(): void {
	veeqa_admin_guard('veeqa_connect');
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- veeqa_admin_guard() ran check_admin_referer() above
	$key    = isset($_POST['veeqa_key']) ? sanitize_text_field(wp_unslash($_POST['veeqa_key'])) : '';
	$result = veeqa_connect($key);
	if (is_wp_error($result)) {
		veeqa_admin_set_notice('error', $result->get_error_message());
	} else {
		veeqa_admin_set_notice('success', __('Connected to veeqa. The JSON-LD appears on your pages as soon as veeqa delivers it.', 'veeqa'));
	}
	wp_safe_redirect(veeqa_settings_page_url());
	exit;
}

function veeqa_handle_disconnect(): void {
	veeqa_admin_guard('veeqa_disconnect');
	veeqa_disconnect_remote();
	veeqa_clear_connection();
	veeqa_admin_set_notice('success', __('Disconnected from veeqa. The plugin no longer prints JSON-LD.', 'veeqa'));
	wp_safe_redirect(veeqa_settings_page_url());
	exit;
}
