<?php
/**
 * The Join page at /join (REQ-277, D-079): the one shared link the team puts in its outreach emails. A person or an organisation
 * sends its own profile; it arrives as a draft for a verifier, nothing is public until they publish it, and then the sender owns
 * it. Part 1 is the profile (kind, name, title or year founded, industry, country, city, website, bio, achievements, photo or
 * logo); part 2 is the sender (name, email, phone, who they are) and the two ticks. The plugin handles the POST at /join and,
 * when it refuses, this page shows the errors with what was typed. No price, package or payment field.
 *
 * @package WhoIsWho
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
wiw_page_band(
	array(
		/* translators: %s: site name */
		'eyebrow' => sprintf( __( 'Join %s', 'whoiswho' ), wiw_site_name() ),
		'title'   => __( 'Add your profile to the directory', 'whoiswho' ),
		'tone'    => 'dark',
		'lede'    => __( 'Tell us about yourself or your organisation. Our team checks every profile before it goes live, and once it is published you can keep it up to date.', 'whoiswho' ),
	)
);
$wiw_lists = wiw_join_lists();
$wiw_kind  = wiw_form_value( 'kind' );
$wiw_rel   = wiw_form_value( 'relationship' );
$wiw_radio = static function ( string $name, string $value, string $label, string $current ): void {
	$id = 'f-' . $name . '-' . $value;
	?>
	<label class="check" for="<?php echo esc_attr( $id ); ?>">
		<input type="radio" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" required <?php checked( $current, $value ); ?>>
		<span><?php echo esc_html( $label ); ?></span>
	</label>
	<?php
};
$wiw_steps = array(
	__( 'Fill in this form. It takes about ten minutes.', 'whoiswho' ),
	__( 'A verifier on our team checks the details and may contact you.', 'whoiswho' ),
	__( 'When it is published you get an email to set a password, so you can keep your profile up to date.', 'whoiswho' ),
);
?>
<section class="section section--tight">
	<div class="wrap form-grid">
		<aside class="form-aside" aria-labelledby="join-how-h">
			<h2 id="join-how-h"><?php esc_html_e( 'How it works', 'whoiswho' ); ?></h2>
			<ol class="ticks">
				<?php foreach ( $wiw_steps as $wiw_line ) : ?>
					<li><?php echo wiw_icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon markup. ?><span><?php echo esc_html( $wiw_line ); ?></span></li>
				<?php endforeach; ?>
			</ol>
			<p class="meta"><?php esc_html_e( 'Listing is free. Your email and phone stay private: they are only for our team to reach you.', 'whoiswho' ); ?></p>
			<p class="meta"><?php esc_html_e( 'Already in the directory? Open your profile and use "Claim this profile" instead.', 'whoiswho' ); ?> <a href="<?php echo esc_url( home_url( '/directory/' ) ); ?>"><?php esc_html_e( 'Search the directory', 'whoiswho' ); ?></a></p>
		</aside>
		<form class="form" method="post" enctype="multipart/form-data" action="<?php echo esc_url( home_url( '/join/' ) ); ?>" data-join novalidate>
			<?php wiw_form_banner(); ?>

			<fieldset>
				<legend><?php esc_html_e( '1. The profile', 'whoiswho' ); ?></legend>
				<div class="field" role="radiogroup" aria-labelledby="join-kind-l"<?php echo '' !== wiw_form_error( 'kind' ) ? ' aria-describedby="f-kind-err"' : ''; ?>>
					<p class="label" id="join-kind-l"><strong><?php esc_html_e( 'This profile is about', 'whoiswho' ); ?></strong> <span class="visually-hidden"><?php esc_html_e( '(required)', 'whoiswho' ); ?></span></p>
					<?php
					$wiw_radio( 'kind', 'person', __( 'A person', 'whoiswho' ), $wiw_kind );
					$wiw_radio( 'kind', 'organisation', __( 'An organisation (a business or an institution)', 'whoiswho' ), $wiw_kind );
					?>
					<?php if ( '' !== wiw_form_error( 'kind' ) ) : ?>
						<p class="err" id="f-kind-err" role="alert"><?php esc_html_e( 'Please choose a person or an organisation.', 'whoiswho' ); ?></p>
					<?php endif; ?>
				</div>
				<?php
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'      => 'name',
						'label'     => __( 'Full name of the person or organisation', 'whoiswho' ),
						'required'  => true,
						'maxlength' => 190,
						'value'     => wiw_form_value( 'name' ),
						'error'     => wiw_form_error( 'name' ),
					)
				);
				?>
				<div data-join-for="person">
					<?php
					get_template_part(
						'template-parts/forms/field',
						null,
						array(
							'name'      => 'current_title',
							'label'     => __( 'Current title', 'whoiswho' ),
							'hint'      => __( 'For example: Chief Executive, Founder, Minister of Health. Optional.', 'whoiswho' ),
							'maxlength' => 200,
							'value'     => wiw_form_value( 'current_title' ),
							'error'     => wiw_form_error( 'current_title' ),
						)
					);
					get_template_part(
						'template-parts/forms/field',
						null,
						array(
							'name'  => 'entrepreneur',
							'type'  => 'checkbox',
							'label' => __( 'I founded or run my own business (list me as an entrepreneur)', 'whoiswho' ),
						)
					);
					?>
				</div>
				<div data-join-for="organisation">
					<?php
					get_template_part(
						'template-parts/forms/field',
						null,
						array(
							'name'    => 'org_kind',
							'type'    => 'select',
							'label'   => __( 'Kind of organisation', 'whoiswho' ),
							'options' => array(
								'business'    => __( 'A business', 'whoiswho' ),
								'institution' => __( 'An institution (public body, university, NGO, association)', 'whoiswho' ),
							),
							'value'   => '' !== wiw_form_value( 'org_kind' ) ? wiw_form_value( 'org_kind' ) : 'business',
							'error'   => wiw_form_error( 'org_kind' ),
						)
					);
					get_template_part(
						'template-parts/forms/field',
						null,
						array(
							'name'      => 'year_founded',
							'label'     => __( 'Year founded', 'whoiswho' ),
							'hint'      => __( 'Four digits, for example 1998. Optional.', 'whoiswho' ),
							'maxlength' => 4,
							'value'     => wiw_form_value( 'year_founded' ),
							'error'     => wiw_form_error( 'year_founded' ),
						)
					);
					?>
				</div>
				<div class="field">
					<label for="f-industry"><?php esc_html_e( 'Main industry', 'whoiswho' ); ?> <span class="visually-hidden"><?php esc_html_e( '(required)', 'whoiswho' ); ?></span></label>
					<select id="f-industry" name="industry" required aria-required="true"<?php echo '' !== wiw_form_error( 'industry' ) ? ' aria-invalid="true" aria-describedby="f-industry-err"' : ''; ?>>
						<option value=""><?php esc_html_e( 'Choose one', 'whoiswho' ); ?></option>
						<?php foreach ( $wiw_lists['industries'] as $wiw_sector ) : ?>
							<optgroup label="<?php echo esc_attr( $wiw_sector['name'] ); ?>">
								<?php foreach ( $wiw_sector['industries'] as $wiw_id => $wiw_name ) : ?>
									<option value="<?php echo esc_attr( (string) $wiw_id ); ?>" <?php selected( wiw_form_value( 'industry' ), (string) $wiw_id ); ?>><?php echo esc_html( $wiw_name ); ?></option>
								<?php endforeach; ?>
							</optgroup>
						<?php endforeach; ?>
						<option value="unsure" <?php selected( wiw_form_value( 'industry' ), 'unsure' ); ?>><?php esc_html_e( 'Not sure: our team will choose', 'whoiswho' ); ?></option>
					</select>
					<?php if ( '' !== wiw_form_error( 'industry' ) ) : ?>
						<p class="err" id="f-industry-err" role="alert"><?php echo esc_html( wiw_form_error( 'industry' ) ); ?></p>
					<?php endif; ?>
				</div>
				<?php
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'     => 'country',
						'type'     => 'select',
						'label'    => __( 'Country', 'whoiswho' ),
						'hint'     => __( 'Where the person mainly works, or where the organisation has its head office.', 'whoiswho' ),
						'required' => true,
						'options'  => $wiw_lists['countries'],
						'value'    => wiw_form_value( 'country' ),
						'error'    => wiw_form_error( 'country' ),
					)
				);
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'      => 'city',
						'label'     => __( 'City', 'whoiswho' ),
						'hint'      => __( 'Optional.', 'whoiswho' ),
						'maxlength' => 120,
						'value'     => wiw_form_value( 'city' ),
						'error'     => wiw_form_error( 'city' ),
					)
				);
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'      => 'website',
						'type'      => 'url',
						'label'     => __( 'Website', 'whoiswho' ),
						'hint'      => __( 'Optional. Start with https://', 'whoiswho' ),
						'maxlength' => 200,
						'value'     => wiw_form_value( 'website' ),
						'error'     => wiw_form_error( 'website' ),
					)
				);
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'      => 'bio',
						'type'      => 'textarea',
						'label'     => __( 'About', 'whoiswho' ),
						'required'  => true,
						'hint'      => __( 'Who you are or what the organisation does, and where. At least a few sentences. Please leave out phone numbers, email and home addresses, and ages.', 'whoiswho' ),
						'maxlength' => 6000,
						'value'     => wiw_form_value( 'bio' ),
						'error'     => wiw_form_error( 'bio' ),
					)
				);
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'      => 'achievement',
						'type'      => 'textarea',
						'label'     => __( 'Key achievements', 'whoiswho' ),
						'hint'      => __( 'Milestones, firsts and awards. Optional.', 'whoiswho' ),
						'maxlength' => 6000,
						'value'     => wiw_form_value( 'achievement' ),
						'error'     => wiw_form_error( 'achievement' ),
					)
				);
				?>
				<div class="field">
					<label for="f-image"><?php esc_html_e( 'Photo or logo', 'whoiswho' ); ?></label>
					<input type="file" id="f-image" name="image" accept="image/jpeg,image/png,image/webp" aria-describedby="f-image-hint<?php echo '' !== wiw_form_error( 'image' ) ? ' f-image-err' : ''; ?>">
					<span class="hint" id="f-image-hint"><?php esc_html_e( 'Optional. JPEG, PNG or WebP, up to 2 MB. Use one you own or may share: a portrait for a person, the logo for an organisation.', 'whoiswho' ); ?></span>
					<?php if ( '' !== wiw_form_error( 'image' ) ) : ?>
						<p class="err" id="f-image-err" role="alert"><?php echo esc_html( wiw_form_error( 'image' ) ); ?></p>
					<?php endif; ?>
				</div>
			</fieldset>

			<fieldset>
				<legend><?php esc_html_e( '2. About you', 'whoiswho' ); ?></legend>
				<p class="hint"><?php esc_html_e( 'Private: only our team sees this. We use it to check the profile and to give you access once it is live.', 'whoiswho' ); ?></p>
				<div class="field" role="radiogroup" aria-labelledby="join-rel-l"<?php echo '' !== wiw_form_error( 'relationship' ) ? ' aria-describedby="f-relationship-err"' : ''; ?>>
					<p class="label" id="join-rel-l"><strong><?php esc_html_e( 'You are', 'whoiswho' ); ?></strong> <span class="visually-hidden"><?php esc_html_e( '(required)', 'whoiswho' ); ?></span></p>
					<?php
					$wiw_radio( 'relationship', 'self', __( 'The person in the profile, or the organisation\'s own staff', 'whoiswho' ), $wiw_rel );
					$wiw_radio( 'relationship', 'representative', __( 'Someone who represents them (for example an agent, assistant or agency)', 'whoiswho' ), $wiw_rel );
					?>
					<?php if ( '' !== wiw_form_error( 'relationship' ) ) : ?>
						<p class="err" id="f-relationship-err" role="alert"><?php esc_html_e( 'Please choose one.', 'whoiswho' ); ?></p>
					<?php endif; ?>
				</div>
				<?php
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'         => 'your_name',
						'label'        => __( 'Your name', 'whoiswho' ),
						'required'     => true,
						'autocomplete' => 'name',
						'maxlength'    => 120,
						'value'        => wiw_form_value( 'your_name' ),
						'error'        => wiw_form_error( 'your_name' ),
					)
				);
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'      => 'role',
						'label'     => __( 'Your role', 'whoiswho' ),
						'hint'      => __( 'For example: Head of Communications. Optional.', 'whoiswho' ),
						'maxlength' => 120,
						'value'     => wiw_form_value( 'role' ),
						'error'     => wiw_form_error( 'role' ),
					)
				);
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'         => 'email',
						'type'         => 'email',
						'label'        => __( 'Your email', 'whoiswho' ),
						'required'     => true,
						'hint'         => __( 'A work address helps us check faster. This becomes your sign-in once the profile is live.', 'whoiswho' ),
						'autocomplete' => 'email',
						'value'        => wiw_form_value( 'email' ),
						'error'        => wiw_form_error( 'email' ),
					)
				);
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'         => 'phone',
						'type'         => 'tel',
						'label'        => __( 'Your phone', 'whoiswho' ),
						'hint'         => __( 'Optional, with the country code, for example +234 803 000 0000.', 'whoiswho' ),
						'autocomplete' => 'tel',
						'maxlength'    => 40,
						'value'        => wiw_form_value( 'phone' ),
						'error'        => wiw_form_error( 'phone' ),
					)
				);
				get_template_part(
					'template-parts/forms/field',
					null,
					array(
						'name'     => 'accurate',
						'type'     => 'checkbox',
						'required' => true,
						'label'    => __( 'The details are accurate, and I am this person or I may act for them', 'whoiswho' ),
						'error'    => wiw_form_error( 'accurate' ),
					)
				);
				get_template_part(
					'template-parts/forms/consent-tick',
					null,
					array(
						'name'  => 'consent',
						'label' => __( 'I agree that you may use these details to check and publish the profile and to contact me about it, as set out in the', 'whoiswho' ),
						'error' => wiw_form_error( 'consent' ),
					)
				);
				?>
			</fieldset>
			<?php
			get_template_part( 'template-parts/forms/bot-check', null, array( 'form' => 'join' ) );
			get_template_part( 'template-parts/forms/privacy-notice' );
			?>
			<button class="btn" type="submit"><?php esc_html_e( 'Send my profile', 'whoiswho' ); ?></button>
		</form>
	</div>
</section>
<?php
get_footer();
