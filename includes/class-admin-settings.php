<?php
/**
 * The page "Settings" (briefing chapter 5, 6 and 8.1). Two parts:
 *
 * - What the service keeps: sender, whom to ask, timing, sending on and
 *   off, mails to the merchant, "Anzeige übernehmen". Counterpart of
 *   fruity-reviews-dev/app/routes/app.einstellungen.tsx; the rules are the
 *   service's (dienst/src/haendler/verwaltung.ts, saveSettings).
 * - What only this shop needs: the order status that means shipped
 *   (decision W3), and where reviews appear (decision W4).
 *
 * Whom to ask: there is no default; the merchant chooses (briefing 8.1).
 * With "only buyers who agreed" the plugin's own checkbox in the checkout is
 * the way consents come in (decision W6), so the plugin reports that way to
 * the service as given; the Shopify app asks the merchant to confirm the
 * wording of Shopify's marketing checkbox instead.
 *
 * The accent colour also colours the stars and bars at the products: the
 * plugin takes it from the service with the next fetch (class-sync.php),
 * which runs right after saving.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Settings in the service and in the shop.
 */
final class Admin_Settings {

	public const SERVICE_ACTION  = 'fruity_reviews_service_settings';
	public const TAKEOVER_ACTION = 'fruity_reviews_takeover';
	public const SHOP_ACTION     = 'fruity_reviews_save_settings';

	public static function register(): void {
		add_action( 'admin_post_' . self::SERVICE_ACTION, array( self::class, 'save_service' ) );
		add_action( 'admin_post_' . self::TAKEOVER_ACTION, array( self::class, 'takeover' ) );
		add_action( 'admin_post_' . self::SHOP_ACTION, array( self::class, 'save_shop' ) );
	}

	/** The service's reasons for not saving (SettingsError), for the merchant. */
	public static function error( string $code ): string {
		$messages = array(
			'wait_days'                => __( 'The waiting time must be between 3 and 30 days.', 'fruity-reviews' ),
			'reminder_days'            => __( 'The reminder interval must be between 3 and 14 days.', 'fruity-reviews' ),
			'privacy_url'              => __( 'The address of the privacy policy must start with https://.', 'fruity-reviews' ),
			'reply_to'                 => __( 'The reply-to address is not a valid email address.', 'fruity-reviews' ),
			'notify_to'                => __( 'The address for notices is not a valid email address.', 'fruity-reviews' ),
			'start_date'               => __( 'The start date is not a valid date.', 'fruity-reviews' ),
			'accent'                   => __( 'The accent colour must be a hex value such as #006890.', 'fruity-reviews' ),
			'logo_url'                 => __( 'The address of the logo must start with https://.', 'fruity-reviews' ),
			'mail_text_long'           => __( 'One of your own mail texts is too long. Subject at most 150 characters, first sentence at most 600.', 'fruity-reviews' ),
			'mail_text_links'          => __( 'Own mail texts may not contain links or HTML.', 'fruity-reviews' ),
			'needs_audience'           => __( 'Missing before you can switch on: Who would you like to ask for reviews?', 'fruity-reviews' ),
			'needs_imprint'            => __( 'Missing before you can switch on: the legal notice. It appears in every email.', 'fruity-reviews' ),
			'needs_reply_to'           => __( 'Missing before you can switch on: the reply-to address.', 'fruity-reviews' ),
			'needs_start_date'         => __( 'Missing before you can switch on: the start date.', 'fruity-reviews' ),
			'needs_consent_path'       => __( 'Missing before you can switch on: a way for buyers to agree.', 'fruity-reviews' ),
			'needs_all_responsibility' => __( 'Missing before you can switch on: your confirmation that sending to all buyers is your responsibility.', 'fruity-reviews' ),
		);
		return $messages[ $code ] ?? __( 'Not saved', 'fruity-reviews' );
	}

	public static function render(): void {
		if ( Plugin::is_connected() ) {
			self::render_service();
		} else {
			Admin::needs_connection();
		}
		self::render_shop();
	}

	private static function render_service(): void {
		$answer = Service::shop_request( 'GET', 'settings' );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			Admin::unreachable();
			return;
		}
		$s     = $answer['body'];
		$start = empty( $s['startDate'] ) ? '' : gmdate( 'Y-m-d', (int) strtotime( (string) $s['startDate'] ) );
		Admin::form_start( self::SERVICE_ACTION );
		?>
		<h2><?php esc_html_e( 'Sender', 'fruity-reviews' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="fr-shop-name"><?php esc_html_e( 'Shop name', 'fruity-reviews' ); ?></label></th>
				<td><input type="text" class="regular-text" id="fr-shop-name" name="shopName" value="<?php echo esc_attr( (string) ( $s['shopName'] ?? '' ) ); ?>">
				<p class="description"><?php esc_html_e( 'Shown as the sender name in the email.', 'fruity-reviews' ); ?></p></td></tr>
			<tr><th scope="row"><label for="fr-reply-to"><?php esc_html_e( 'Reply-to address', 'fruity-reviews' ); ?></label></th>
				<td><input type="email" class="regular-text" id="fr-reply-to" name="replyTo" value="<?php echo esc_attr( (string) ( $s['replyTo'] ?? '' ) ); ?>">
				<p class="description"><?php esc_html_e( 'Replies from your customers go to this address.', 'fruity-reviews' ); ?></p></td></tr>
			<tr><th scope="row"><label for="fr-imprint"><?php esc_html_e( 'Legal notice', 'fruity-reviews' ); ?></label></th>
				<td><textarea class="large-text" rows="4" id="fr-imprint" name="imprint"><?php echo esc_textarea( (string) ( $s['imprint'] ?? '' ) ); ?></textarea>
				<p class="description"><?php esc_html_e( 'Shown at the end of every email. Sending cannot be switched on without a legal notice.', 'fruity-reviews' ); ?></p></td></tr>
			<tr><th scope="row"><label for="fr-privacy"><?php esc_html_e( 'Privacy policy', 'fruity-reviews' ); ?></label></th>
				<td><input type="url" class="regular-text" id="fr-privacy" name="privacyUrl" value="<?php echo esc_attr( (string) ( $s['privacyUrl'] ?? '' ) ); ?>" placeholder="https://">
				<p class="description"><?php esc_html_e( 'Linked below the review form.', 'fruity-reviews' ); ?></p></td></tr>
			<?php $formal = Plugin::formal_address(); ?>
			<tr><th scope="row"><?php esc_html_e( 'Form of address', 'fruity-reviews' ); ?></th>
				<td><fieldset>
				<legend class="screen-reader-text"><?php esc_html_e( 'Form of address', 'fruity-reviews' ); ?></legend>
				<label><input type="radio" name="address" value="du" <?php checked( ! $formal ); ?>> <?php esc_html_e( 'Informal (du)', 'fruity-reviews' ); ?></label><br>
				<label><input type="radio" name="address" value="sie" <?php checked( $formal ); ?>> <?php esc_html_e( 'Formal (Sie)', 'fruity-reviews' ); ?></label>
				<p class="description"><?php esc_html_e( 'How German emails, the review form and the notices in your checkout address your customers. English has one form only.', 'fruity-reviews' ); ?></p>
				</fieldset></td></tr>
		</table>

		<h2><?php esc_html_e( 'Email to your customers', 'fruity-reviews' ); ?></h2>
		<?php if ( ! Admin::includes( 'branding' ) ) : ?>
			<p class="description"><?php esc_html_e( 'In Gratis the invitation goes out without your logo, colour and own wording. They are part of Mittel and Groß; what you enter here is kept.', 'fruity-reviews' ); ?></p>
		<?php endif; ?>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="fr-logo"><?php esc_html_e( 'Logo', 'fruity-reviews' ); ?></label></th>
				<td><input type="url" class="large-text" id="fr-logo" name="logoUrl" value="<?php echo esc_attr( (string) ( $s['logoUrl'] ?? '' ) ); ?>" placeholder="https://">
				<p class="description"><?php esc_html_e( 'Address of an image, for example from your media library, PNG or JPG. It appears at the top of the email, up to 64 pixels high; SVG is not shown by many email programs. Without a logo the shop name stands there.', 'fruity-reviews' ); ?></p></td></tr>
			<tr><th scope="row"><label for="fr-accent"><?php esc_html_e( 'Accent colour', 'fruity-reviews' ); ?></label></th>
				<td><input type="text" class="regular-text code" id="fr-accent" name="accent" value="<?php echo esc_attr( (string) ( $s['accent'] ?? '' ) ); ?>" placeholder="#2b2622" pattern="#[0-9a-fA-F]{6}">
				<p class="description"><?php esc_html_e( 'For the button and the stars in the email and the review form, and for the stars at your products, as a hex value such as #006890. Empty: dark brown in the email, golden at the products.', 'fruity-reviews' ); ?></p></td></tr>
		</table>
		<p><?php esc_html_e( 'You can word the subject and the first sentence yourself, separately for German and English orders. Empty fields use the text shown in light grey. {shop} is replaced by the name of your shop. Layout, stars and button of the email stay as they are.', 'fruity-reviews' ); ?></p>
		<?php
		$mail_labels = array(
			'invitationSubject' => __( 'Invitation, subject', 'fruity-reviews' ),
			'invitationText'    => __( 'Invitation, first sentence', 'fruity-reviews' ),
			'reminderSubject'   => __( 'Reminder, subject', 'fruity-reviews' ),
			'reminderText'      => __( 'Reminder, first sentence', 'fruity-reviews' ),
		);
		$languages   = array(
			'de' => __( 'German', 'fruity-reviews' ),
			'en' => __( 'English', 'fruity-reviews' ),
		);
		?>
		<table class="form-table" role="presentation">
			<?php foreach ( $languages as $lang => $lang_label ) : ?>
				<?php foreach ( $mail_labels as $field => $field_label ) : ?>
					<?php
					$id          = 'fr-mail-' . $lang . '-' . $field;
					$value       = (string) ( $s['mailTexts'][ $lang ][ $field ] ?? '' );
					$placeholder = (string) ( $s['mailDefaults'][ $lang ][ $field ] ?? '' );
					$name        = 'mailText[' . $lang . '][' . $field . ']';
					?>
					<tr><th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $lang_label . ': ' . $field_label ); ?></label></th>
						<td>
						<?php if ( str_ends_with( $field, 'Subject' ) ) : ?>
							<input type="text" class="large-text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" maxlength="150">
						<?php else : ?>
							<textarea class="large-text" rows="2" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" maxlength="600"><?php echo esc_textarea( $value ); ?></textarea>
						<?php endif; ?>
						</td></tr>
				<?php endforeach; ?>
			<?php endforeach; ?>
		</table>

		<h2><?php esc_html_e( 'Who would you like to ask for reviews?', 'fruity-reviews' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'Recipients', 'fruity-reviews' ); ?></th>
				<td><fieldset>
				<legend class="screen-reader-text"><?php esc_html_e( 'Who would you like to ask for reviews?', 'fruity-reviews' ); ?></legend>
				<p><label><input type="radio" name="audience" value="consented" <?php checked( 'consented', $s['audience'] ?? null ); ?>> <strong><?php esc_html_e( 'Only buyers who have consented (recommended)', 'fruity-reviews' ); ?></strong></label><br>
					<span class="description"><?php esc_html_e( 'The legally safest option. Your checkout then shows a checkbox of its own for review requests, unticked; only buyers who tick it get an invitation.', 'fruity-reviews' ); ?></span></p>
				<p><label><input type="radio" name="audience" value="all" <?php checked( 'all', $s['audience'] ?? null ); ?>> <strong><?php esc_html_e( 'All buyers', 'fruity-reviews' ); ?></strong></label><br>
					<span class="description"><?php esc_html_e( 'Every buyer gets an invitation, also when you ask past orders. A review request by email is advertising (BGH, VI ZR 225/17); without consent it is allowed only if the buyer was told of the right to object when giving the email address. Fruity Reviews does not check this.', 'fruity-reviews' ); ?></span></p>
				<p style="margin-left:1.8em;"><label><input type="checkbox" name="allResponsibility" value="1" <?php checked( ! empty( $s['allResponsibility']['confirmed'] ) ); ?>> <?php esc_html_e( 'I am solely responsible for review requests to all buyers being allowed, for example through a consent or my own notice of the right to object when the email address is collected (UWG § 7 Abs. 3). Deviating from § 9 (1) of the terms of use, the service then also writes to orders without its own notice.', 'fruity-reviews' ); ?></label></p>
				<p style="margin-left:1.8em;"><label><input type="checkbox" name="objectionNotice" value="1" <?php checked( ! empty( $s['objectionNotice'] ) || ( 'all' === ( $s['audience'] ?? null ) && empty( $s['allResponsibility']['confirmed'] ) ) ); ?>> <?php esc_html_e( 'Show the notice of the right to object from Fruity Reviews in the checkout and below the PayPal buttons (optional, as fine print)', 'fruity-reviews' ); ?></label></p>
				</fieldset></td></tr>
		</table>

		<h2><?php esc_html_e( 'Timing', 'fruity-reviews' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="fr-wait"><?php esc_html_e( 'Waiting time after shipping, in days', 'fruity-reviews' ); ?></label></th>
				<td><input type="number" min="3" max="30" id="fr-wait" name="waitDays" value="<?php echo esc_attr( (string) ( $s['waitDays'] ?? 7 ) ); ?>" class="small-text"></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Reminder', 'fruity-reviews' ); ?></th>
				<td><label><input type="checkbox" name="reminder" value="1" <?php checked( ! empty( $s['reminder'] ) ); ?>> <?php esc_html_e( 'Send a reminder if no review has been left yet', 'fruity-reviews' ); ?></label><br>
				<label for="fr-reminder-days"><?php esc_html_e( 'Reminder interval, in days', 'fruity-reviews' ); ?></label>
				<input type="number" min="3" max="14" id="fr-reminder-days" name="reminderDays" value="<?php echo esc_attr( (string) ( $s['reminderDays'] ?? 7 ) ); ?>" class="small-text"></td></tr>
			<tr><th scope="row"><label for="fr-start"><?php esc_html_e( 'Start date', 'fruity-reviews' ); ?></label></th>
				<td><input type="date" id="fr-start" name="startDate" value="<?php echo esc_attr( $start ); ?>">
				<p class="description"><?php esc_html_e( 'Only orders shipped from this day on get an invitation. This way customers do not get emails from two tools.', 'fruity-reviews' ); ?></p></td></tr>
		</table>

		<h2><?php esc_html_e( 'Sending', 'fruity-reviews' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'Sending', 'fruity-reviews' ); ?></th>
				<td><label><input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $s['enabled'] ) ); ?>> <?php esc_html_e( 'Sending switched on', 'fruity-reviews' ); ?></label><br>
				<label><input type="checkbox" name="paused" value="1" <?php checked( ! empty( $s['paused'] ) ); ?>> <?php esc_html_e( 'Pause sending', 'fruity-reviews' ); ?></label>
				<p class="description"><?php esc_html_e( 'Scheduled invitations are kept and go out after the pause.', 'fruity-reviews' ); ?></p></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Notices to you', 'fruity-reviews' ); ?></th>
				<td><label><input type="checkbox" name="notify" value="1" <?php checked( ! empty( $s['notify'] ) ); ?>> <?php esc_html_e( 'Mail me about reviews waiting for approval, reviews with 1 to 3 stars and reports', 'fruity-reviews' ); ?></label><br>
				<label><input type="checkbox" name="notifyAll" value="1" <?php checked( ! empty( $s['notifyAll'] ) ); ?>> <?php esc_html_e( 'Also about every other new review, with 4 or 5 stars and no text', 'fruity-reviews' ); ?></label><br>
				<?php if ( ! Admin::includes( 'merchant_mails' ) ) : ?>
					<span class="description"><?php esc_html_e( 'In Gratis you get the reports of visitors only. Mails about waiting and low reviews are part of Mittel and Groß.', 'fruity-reviews' ); ?></span><br>
				<?php endif; ?>
				<label for="fr-notify-to"><?php esc_html_e( 'To another address than the reply-to address', 'fruity-reviews' ); ?></label>
				<input type="email" class="regular-text" id="fr-notify-to" name="notifyTo" value="<?php echo esc_attr( (string) ( $s['notifyTo'] ?? '' ) ); ?>"></td></tr>
		</table>
		<?php
		submit_button( __( 'Save', 'fruity-reviews' ) );
		echo '</form>';

		$taken = ! empty( $s['display']['takenOver'] );
		echo '<h2>' . esc_html__( 'Take over the display', 'fruity-reviews' ) . '</h2>';
		echo '<p>' . esc_html__( 'Until you take over, your shop keeps showing WooCommerce\'s own stars and reviews, and these reviews appear next to them. Once taken over, the stars in your shop, in product lists and for search engines show these reviews, and WooCommerce\'s own review form is closed. WooCommerce\'s own reviews are not changed; switching back shows them again.', 'fruity-reviews' ) . '</p>';
		if ( $taken ) {
			/* translators: 1: user, 2: date */
			echo '<p><strong>' . esc_html( sprintf( __( 'Taken over by %1$s on %2$s.', 'fruity-reviews' ), (string) ( $s['display']['by'] ?? '' ), Admin::date( $s['display']['at'] ?? null ) ) ) . '</strong></p>';
		} else {
			Takeover_Check::render();
		}
		Admin::form_start( self::TAKEOVER_ACTION, array( 'takenOver' => $taken ? '0' : '1' ) );
		submit_button( $taken ? __( 'Show WooCommerce\'s reviews again', 'fruity-reviews' ) : __( 'Take over the display', 'fruity-reviews' ), $taken ? 'secondary' : 'primary', 'submit' );
		echo '</form>';
	}

	private static function render_shop(): void {
		$trigger = Orders::trigger_status();
		echo '<h2>' . esc_html__( 'In this shop', 'fruity-reviews' ) . '</h2>';
		Admin::form_start( self::SHOP_ACTION );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="fruity-reviews-trigger"><?php esc_html_e( 'Order status that means shipped', 'fruity-reviews' ); ?></label></th>
				<td>
					<select id="fruity-reviews-trigger" name="trigger_status">
						<?php foreach ( Orders::selectable_statuses() as $status => $label ) : ?>
							<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $trigger, $status ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'The waiting time before the invitation starts when an order reaches this status. Usually "Completed".', 'fruity-reviews' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'At the product page', 'fruity-reviews' ); ?></th>
				<td>
					<label><input type="checkbox" name="auto_display" value="yes" <?php checked( Placement::automatic() ); ?>> <?php esc_html_e( 'Show reviews at the product page by themselves', 'fruity-reviews' ); ?></label>
					<p class="description"><?php esc_html_e( 'Switch off if you place the blocks "Review stars" and "Review list" or the shortcodes [fruity_reviews_stars] and [fruity_reviews_list] yourself.', 'fruity-reviews' ); ?></p>
					<fieldset><legend><?php esc_html_e( 'Stars at the title', 'fruity-reviews' ); ?></legend>
						<label><input type="radio" name="star_position" value="below" <?php checked( ! Placement::above_title() ); ?>> <?php esc_html_e( 'below the title', 'fruity-reviews' ); ?></label>
						<label><input type="radio" name="star_position" value="above" <?php checked( Placement::above_title() ); ?>> <?php esc_html_e( 'above the title', 'fruity-reviews' ); ?></label>
					</fieldset>
					<fieldset><legend><?php esc_html_e( 'Number of reviews next to the stars', 'fruity-reviews' ); ?></legend>
						<?php $shape = Display::count_shape(); ?>
						<label><input type="radio" name="star_count" value="brackets" <?php checked( 'brackets', $shape ); ?>> <?php esc_html_e( 'in brackets: 4.5 (2 reviews)', 'fruity-reviews' ); ?></label>
						<label><input type="radio" name="star_count" value="plain" <?php checked( 'plain', $shape ); ?>> <?php esc_html_e( 'without brackets: 4.5 2 reviews', 'fruity-reviews' ); ?></label>
						<label><input type="radio" name="star_count" value="none" <?php checked( 'none', $shape ); ?>> <?php esc_html_e( 'no number: 4.5', 'fruity-reviews' ); ?></label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Once the display is taken over, the stars also show in product lists (shop, categories, search).', 'fruity-reviews' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Search engines', 'fruity-reviews' ); ?></th>
				<td>
					<label><input type="checkbox" name="structured_data" value="yes" <?php checked( 'no' !== get_option( Placement::OPTION_STRUCTURED_DATA, 'yes' ) ); ?>> <?php esc_html_e( 'Reviews in the structured data of the product', 'fruity-reviews' ); ?></label>
					<p class="description"><?php esc_html_e( 'Takes effect once the display is taken over. Switch off if your theme or an SEO plugin outputs ratings itself.', 'fruity-reviews' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Preview', 'fruity-reviews' ); ?></th>
				<td>
					<label><input type="checkbox" name="preview" value="yes" <?php checked( 'yes' === get_option( Preview::OPTION ) ); ?>> <?php esc_html_e( 'Show sample reviews at products without reviews, to administrators only', 'fruity-reviews' ); ?></label>
					<p class="description"><?php esc_html_e( 'For styling the display before the first real review. Visitors never see the samples; they are not sent to search engines and do not count anywhere.', 'fruity-reviews' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Colour of the stars', 'fruity-reviews' ); ?></th>
				<td><fieldset>
					<?php $colour = (string) get_option( Display::OPTION_STAR_COLOUR, 'google' ); ?>
					<label><input type="radio" name="star_colour" value="google" <?php checked( ! in_array( $colour, array( 'accent', 'custom' ), true ) ); ?>> <?php esc_html_e( 'Yellow as at Google', 'fruity-reviews' ); ?> <span aria-hidden="true" style="color:<?php echo esc_attr( Display::GOOGLE_YELLOW ); ?>">★★★★★</span></label><br>
					<label><input type="radio" name="star_colour" value="accent" <?php checked( 'accent', $colour ); ?>> <?php esc_html_e( 'The accent colour of your emails', 'fruity-reviews' ); ?></label><br>
					<label><input type="radio" name="star_colour" value="custom" <?php checked( 'custom', $colour ); ?>> <?php esc_html_e( 'Own colour', 'fruity-reviews' ); ?></label>
					<input type="color" name="star_custom" value="<?php echo esc_attr( (string) ( sanitize_hex_color( (string) get_option( Display::OPTION_STAR_CUSTOM, '' ) ) ?: Display::GOOGLE_YELLOW ) ); ?>" aria-label="<?php esc_attr_e( 'Own colour', 'fruity-reviews' ); ?>">
				</fieldset>
				<p class="description"><?php esc_html_e( 'For the stars and the bars of the distribution in your shop, at the title, in lists and at the reviews.', 'fruity-reviews' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Credit', 'fruity-reviews' ); ?></th>
				<td>
					<label><input type="checkbox" name="show_credit" value="yes" <?php checked( 'yes' === get_option( Display::OPTION_CREDIT ) ); ?>> <?php esc_html_e( 'Show the line "Reviews collected with Fruity Reviews" under the review list', 'fruity-reviews' ); ?></label>
					<p class="description"><?php esc_html_e( 'Off unless you switch it on. A plain link to fruity-reviews.de that search engines do not follow. Nothing else depends on it.', 'fruity-reviews' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
		submit_button();
		echo '</form>';
		if ( Plugin::is_connected() ) {
			echo '<h2>' . esc_html__( 'Connection', 'fruity-reviews' ) . '</h2>';
			echo '<p>' . esc_html__( 'Disconnecting stops all mails of this shop at once. Your reviews stay in the service for 90 days; connecting this site again within that time finds them. Before they are deleted you get a mail with a link to export them.', 'fruity-reviews' ) . '</p>';
			Admin::form_start( Admin::DISCONNECT_ACTION );
			submit_button( __( 'Disconnect', 'fruity-reviews' ), 'delete', 'submit' );
			echo '</form>';
		}
	}

	/**
	 * The own wording for the mails from the form, per language and field.
	 * Empty fields are sent empty: the service then uses its template.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function mail_texts(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in save_service().
		$given = isset( $_POST['mailText'] ) && is_array( $_POST['mailText'] ) ? wp_unslash( $_POST['mailText'] ) : array();
		$texts = array();
		foreach ( array( 'de', 'en' ) as $lang ) {
			foreach ( array( 'invitationSubject', 'invitationText', 'reminderSubject', 'reminderText' ) as $field ) {
				$texts[ $lang ][ $field ] = sanitize_textarea_field( (string) ( $given[ $lang ][ $field ] ?? '' ) );
			}
		}
		return $texts;
	}

	/** Sends the settings to the service; it checks them and says what is missing. */
	public static function save_service(): void {
		Admin::guard();
		check_admin_referer( self::SERVICE_ACTION );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked right above.
		$text     = fn( string $key ) => isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		$audience = in_array( $text( 'audience' ), array( 'all', 'consented' ), true ) ? $text( 'audience' ) : null;
		$body     = array(
			'shopName'          => $text( 'shopName' ),
			'replyTo'           => $text( 'replyTo' ),
			'imprint'           => isset( $_POST['imprint'] ) ? sanitize_textarea_field( wp_unslash( $_POST['imprint'] ) ) : '',
			'privacyUrl'        => $text( 'privacyUrl' ),
			'accent'            => $text( 'accent' ),
			'logoUrl'           => isset( $_POST['logoUrl'] ) ? esc_url_raw( wp_unslash( $_POST['logoUrl'] ), array( 'https' ) ) : '',
			'mailTexts'         => self::mail_texts(),
			'audience'          => $audience,
			'waitDays'          => (int) $text( 'waitDays' ),
			'reminder'          => isset( $_POST['reminder'] ),
			'reminderDays'      => (int) $text( 'reminderDays' ),
			'startDate'         => $text( 'startDate' ),
			'enabled'           => isset( $_POST['enabled'] ),
			'paused'            => isset( $_POST['paused'] ),
			'notify'            => isset( $_POST['notify'] ),
			'notifyAll'         => isset( $_POST['notifyAll'] ),
			'notifyTo'          => $text( 'notifyTo' ),
			'address'           => 'sie' === $text( 'address' ) ? 'sie' : 'du',
			// The plugin's own checkbox in the checkout is the way consents come in (decision W6).
			'checkoutConsent'   => 'consented' === $audience,
			// The merchant's own word for "all buyers", like the automatic collection of other review services (entscheidungen.md, Nr. 24).
			'allResponsibility' => 'all' === $audience && isset( $_POST['allResponsibility'] ),
			'objectionNotice'   => 'all' === $audience && isset( $_POST['objectionNotice'] ),
			'user'              => Admin::user(),
		);
		// phpcs:enable
		$answer = Service::shop_request( 'PUT', 'settings', $body );
		// Whether the checkout shows the checkbox follows the choice: fetch it now.
		Sync::run();
		if ( 200 === $answer['status'] ) {
			// The notice on the right to object stands on product pages too (class-consent.php).
			Cache::purge_all();
			Admin::back( 'settings', array( 'notice' => 'saved' ) );
		}
		if ( 422 === $answer['status'] && ! empty( $answer['body']['errors'] ) ) {
			Admin::back( 'settings', array( 'errors' => implode( ',', array_map( 'sanitize_key', (array) $answer['body']['errors'] ) ) ) );
		}
		Admin::back( 'settings', array( 'problem' => 'unreachable' ) );
	}

	/** "Anzeige übernehmen" on or off; the shop follows with the next fetch, done at once here. */
	public static function takeover(): void {
		Admin::guard();
		check_admin_referer( self::TAKEOVER_ACTION );
		$on     = isset( $_POST['takenOver'] ) && '1' === $_POST['takenOver'];
		// The merchant has decided: no automatic takeover any more.
		update_option( Takeover_Check::OPTION_DONE, 'yes', false );
		$answer = Service::shop_request( 'PUT', 'settings/display', array( 'takenOver' => $on, 'user' => Admin::user() ) );
		Sync::run();
		Cache::purge_all();
		Admin::back( 'settings', 200 === $answer['status'] ? array( 'notice' => 'saved' ) : array( 'problem' => 'unreachable' ) );
	}

	/** Saves what only this shop needs. Only statuses offered in the form are taken. */
	public static function save_shop(): void {
		Admin::guard();
		check_admin_referer( self::SHOP_ACTION );
		$status = isset( $_POST['trigger_status'] ) ? sanitize_key( wp_unslash( $_POST['trigger_status'] ) ) : '';
		$saved  = array_key_exists( $status, Orders::selectable_statuses() );
		if ( $saved ) {
			update_option( Orders::OPTION_TRIGGER, $status, false );
			update_option( Placement::OPTION_AUTO, isset( $_POST['auto_display'] ) ? 'yes' : 'no', false );
			update_option( Placement::OPTION_STRUCTURED_DATA, isset( $_POST['structured_data'] ) ? 'yes' : 'no', false );
			update_option( Placement::OPTION_STAR_POSITION, isset( $_POST['star_position'] ) && 'above' === $_POST['star_position'] ? 'above' : 'below', false );
			$shape = isset( $_POST['star_count'] ) ? sanitize_key( wp_unslash( $_POST['star_count'] ) ) : 'brackets';
			update_option( Display::OPTION_STAR_COUNT, in_array( $shape, array( 'plain', 'none' ), true ) ? $shape : 'brackets', false );
			update_option( Display::OPTION_CREDIT, isset( $_POST['show_credit'] ) ? 'yes' : 'no', false );
			update_option( Preview::OPTION, isset( $_POST['preview'] ) ? 'yes' : 'no', false );
			$colour = isset( $_POST['star_colour'] ) ? sanitize_key( wp_unslash( $_POST['star_colour'] ) ) : 'google';
			update_option( Display::OPTION_STAR_COLOUR, in_array( $colour, array( 'accent', 'custom' ), true ) ? $colour : 'google', false );
			$custom = isset( $_POST['star_custom'] ) ? sanitize_hex_color( wp_unslash( $_POST['star_custom'] ) ) : '';
			update_option( Display::OPTION_STAR_CUSTOM, (string) $custom, false );
			// What visitors see changed; a page cache would keep the old pages.
			Cache::purge_all();
		}
		Admin::back( 'settings', $saved ? array( 'notice' => 'saved' ) : array() );
	}
}
