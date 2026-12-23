<?php
/**
 * Public visa-agreement page for clients who do not come through checkout.
 *
 * The page is a normal WordPress page. The form is plain HTML. The primary
 * applicant is the Firma signer. Other party blocks become the same textarea
 * overrides as checkout. No product and no order.
 *
 * @package UnoSignature
 */

namespace UnoSignature;

if (!defined('ABSPATH')) {
	exit;
}

final class WalkinAgreement {
	private const TITLES = ['Mr.', 'Mrs.', 'Ms.', 'Miss', 'Mx.', 'Dr.'];

	/**
	 * Address and phone match snippet 194 (EPO latinaddress and phonenumber).
	 * A phone also needs 7 to 15 digits. Names match the checkout Latin check.
	 * Postcode stays Latin: the EPO unicode rule also allows Cyrillic.
	 *
	 * @var array<string, string>
	 */
	private const FORMAT_RULES = [
		'name'     => '^[A-Za-z\'\\.\\-\\s,/]+$',
		'address'  => '^[A-Za-z0-9\\s.,\\-/\'#]+$',
		'postcode' => '^[A-Za-z0-9][A-Za-z0-9 \\-]*$',
		'phone'    => '^\\+?[0-9()\\s-]+$',
		'company'  => '^[A-Za-z0-9&.,\'\\/()\\-\\s]+$',
		'abn'      => '^[0-9][0-9 ]*$',
		'position' => '^[A-Za-z0-9&.,\'\\/()\\-\\s]+$',
	];

	/**
	 * @var array<string, string>
	 */
	private const FIELD_FORMAT = [
		'first_name'   => 'name',
		'last_name'    => 'name',
		'address'      => 'address',
		'city_region'  => 'address',
		'country'      => 'name',
		'postcode'     => 'postcode',
		'messenger'    => 'phone',
		'company_name' => 'company',
		'abn'          => 'abn',
		'position'     => 'position',
	];

	private const ADULT_FIELDS = [
		'first_name',
		'last_name',
		'address',
		'city_region',
		'postcode',
		'country',
		'email',
		'messenger',
	];

	public static function init(): void {
		add_filter('the_content', [self::class, 'append_form']);
		add_action('rest_api_init', [self::class, 'register_routes']);
	}

	public static function append_form(string $content): string {
		if (!is_singular('page') || !in_the_loop() || !is_main_query()) {
			return $content;
		}

		$post = get_post();
		if (!$post instanceof \WP_Post) {
			return $content;
		}

		$rule = self::rule_for_page((int) $post->ID);
		if ($rule === null) {
			return $content;
		}

		$content = str_replace('[unosignature_visa_agreement]', '', $content);
		return $content . self::render_form($rule);
	}

	public static function register_routes(): void {
		register_rest_route('firma/v1', '/walkin-signing', [
			'methods'             => 'POST',
			'callback'            => [self::class, 'handle_request'],
			'permission_callback' => '__return_true',
		]);
	}

	public static function handle_request(\WP_REST_Request $request): \WP_REST_Response {
		$posted = wp_unslash($_POST);
		if (!is_array($posted)) {
			$posted = [];
		}

		$token = (string) ($posted['unosignature_walkin_token'] ?? $request->get_param('unosignature_walkin_token'));
		if (!self::token_is_valid($token)) {
			return self::error_response(self::text('expired'), 403);
		}

		$page_id = absint($posted['unosignature_walkin_page'] ?? $request->get_param('unosignature_walkin_page'));
		$rule = self::rule_for_page($page_id);
		if ($rule === null) {
			return self::error_response(self::text('not_configured'), 500);
		}

		$agreement_group = (string) ($rule['agreement_group'] ?? '');
		$is_business = Config::is_business_visa_agreement_group($agreement_group);
		$parties = $is_business ? self::business_parties_from_post($posted) : self::parties_from_post($posted);
		$primary = is_array($parties['primary'] ?? null) ? $parties['primary'] : [];
		$signer = $is_business ? self::signer_from_business_representative($parties) : self::signer_from_primary($primary);
		$parties_error = $is_business ? self::business_sections_error($posted) : self::included_sections_error($posted);
		if (is_wp_error($signer) || $parties_error instanceof \WP_Error) {
			$fields = [];
			$message = '';
			if (is_wp_error($signer)) {
				$data = $signer->get_error_data();
				$fields = is_array($data) && is_array($data['fields'] ?? null) ? $data['fields'] : [];
				$message = $signer->get_error_message();
			}
			if ($parties_error instanceof \WP_Error) {
				$data = $parties_error->get_error_data();
				$more = is_array($data) && is_array($data['fields'] ?? null) ? $data['fields'] : [];
				$fields = array_values(array_merge($fields, $more));
				if ($message === '') {
					$message = $parties_error->get_error_message();
				}
			}
			return self::error_response($message, 400, $fields);
		}

		$api_key = Config::get_firma_api_key();
		if ($api_key === '') {
			return self::error_response(self::text('unavailable'), 500);
		}

		$template_id = (string) $rule['template_id'];
		$email = (string) $signer['billing_email'];
		$fingerprint = uno_signing_context_fingerprint($email, $template_id, $agreement_group, $signer, [], $parties);
		$active = uno_get_active_request($email, $template_id);
		$active_group = is_array($active) ? (string) ($active['agreement_group'] ?? '') : '';
		$same_group = $active_group === '' || $active_group === $agreement_group;

		if (is_array($active) && $same_group) {
			$active_id = (string) ($active['request_id'] ?? '');
			$active_fp = (string) ($active['fingerprint'] ?? '');
			$same_attempt = $active_fp !== '' && hash_equals($active_fp, $fingerprint);

			if (!$same_attempt && $active_id !== '' && uno_signing_request_in_declined_cooloff($api_key, $active_id)) {
				return self::error_response(self::text('declined'), 409);
			}

			if ($same_attempt && $active_id !== '' && !empty($active['sign_url'])) {
				return new \WP_REST_Response([
					'sign_url'   => (string) $active['sign_url'],
					'request_id' => $active_id,
				], 200);
			}

			if (!$same_attempt && $active_id !== '') {
				uno_cancel_signing_request($api_key, $active_id, 'Walk-in agreement details changed; creating a new agreement.');
				uno_delete_active_request($email, $template_id);
			}
		}

		$lock_key = 'firma_walkin_lock_' . md5(strtolower($email) . '|' . $template_id);
		if (get_transient($lock_key)) {
			return self::error_response(self::text('wait'), 429);
		}
		set_transient($lock_key, 1, 20);

		$payload = uno_build_firma_create_payload($rule, $agreement_group, $signer, [], $parties);
		$created = self::create_and_send($api_key, $payload);
		delete_transient($lock_key);

		if (is_wp_error($created)) {
			uno_debug([
				'scope' => 'walkin',
				'step'  => 'create_failed',
				'error' => $created->get_error_code(),
			], true);
			return self::error_response(self::text('error'), 502);
		}

		uno_set_active_request(
			$email,
			$template_id,
			$created['request_id'],
			$created['sign_url'],
			$fingerprint,
			$agreement_group
		);

		return new \WP_REST_Response([
			'sign_url'   => $created['sign_url'],
			'request_id' => $created['request_id'],
		], 200);
	}

	/**
	 * @param array<string, mixed> $rule
	 */
	private static function render_form(array $rule): string {
		if (Config::is_business_visa_agreement_group((string) ($rule['agreement_group'] ?? ''))) {
			return self::render_business_form();
		}

		$labels = self::labels();
		ob_start();
		echo '<form id="unosignature-walkin" class="unosignature-walkin" method="post" action="" novalidate>';
		echo '<input type="hidden" name="unosignature_walkin_token" value="' . esc_attr(self::form_token()) . '">';
		echo '<input type="hidden" name="unosignature_walkin_page" value="' . esc_attr((string) get_queried_object_id()) . '">';

		echo '<div class="unosignature-walkin-board">';
		echo '<div class="unosignature-walkin-col" data-col="left">';
		echo '<fieldset class="unosignature-walkin-party unosignature-walkin-primary">';
		echo '<legend>' . esc_html($labels['primary']) . '</legend>';
		self::title_fields('primary[title]', $labels['title'], true);
		self::adult_fields('primary', true);
		self::input_field('primary[birthdate]', $labels['birthdate'], 'date', true);
		echo '</fieldset>';
		echo '</div>';
		echo '<div class="unosignature-walkin-col" data-col="right">';
		echo '<fieldset class="unosignature-walkin-party unosignature-walkin-others">';
		echo '<legend>' . esc_html($labels['others']) . '</legend>';
		foreach (self::optional_sections() as $key) {
			echo '<label class="unosignature-walkin-toggle"><input type="checkbox" name="include[' . esc_attr($key) . ']" value="1" data-unosignature-toggle="' . esc_attr($key) . '"> ' . esc_html($labels[$key]) . '</label>';
		}
		echo '</fieldset>';
		echo '</div>';
		echo '</div>';
		echo '<div class="unosignature-walkin-tiles">';

		foreach (['spouse', 'representative', 'sponsor'] as $key) {
			echo '<fieldset class="unosignature-walkin-party" data-unosignature-section="' . esc_attr($key) . '" hidden disabled>';
			echo '<legend>' . esc_html($labels[$key]) . '</legend>';
			self::adult_fields($key, false);
			echo '</fieldset>';
		}

		self::repeater('additional', $labels['adult'], $labels['add_adult'], $labels['remove'], false);
		self::repeater('children', $labels['child'], $labels['add_child'], $labels['remove'], true);
		echo '</div>';

		echo '<p id="unosignature-walkin-status" role="status"></p>';
		echo '<p class="unosignature-walkin-actions">';
		echo '<button type="submit" id="unosignature-walkin-submit">' . esc_html($labels['submit']) . '</button>';
		echo '</p>';
		echo '</form>';
		self::print_script($labels);
		return (string) ob_get_clean();
	}

	private static function render_business_form(): string {
		$labels = self::labels();
		ob_start();
		echo '<form id="unosignature-walkin" class="unosignature-walkin" method="post" action="" novalidate>';
		echo '<input type="hidden" name="unosignature_walkin_token" value="' . esc_attr(self::form_token()) . '">';
		echo '<input type="hidden" name="unosignature_walkin_page" value="' . esc_attr((string) get_queried_object_id()) . '">';

		echo '<div class="unosignature-walkin-board">';
		echo '<div class="unosignature-walkin-col" data-col="left">';
		echo '<fieldset class="unosignature-walkin-party unosignature-walkin-primary">';
		echo '<legend>' . esc_html($labels['representative']) . '</legend>';
		self::business_representative_fields();
		echo '</fieldset>';
		echo '</div>';
		echo '<div class="unosignature-walkin-col" data-col="right">';
		echo '<fieldset class="unosignature-walkin-party unosignature-walkin-company">';
		echo '<legend>' . esc_html($labels['company']) . '</legend>';
		self::company_fields();
		echo '</fieldset>';
		echo '</div>';
		echo '</div>';

		echo '<p id="unosignature-walkin-status" role="status"></p>';
		echo '<p class="unosignature-walkin-actions">';
		echo '<button type="submit" id="unosignature-walkin-submit">' . esc_html($labels['submit']) . '</button>';
		echo '</p>';
		echo '</form>';
		self::print_script($labels);
		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $posted
	 * @return array<string, mixed>
	 */
	private static function parties_from_post(array $posted): array {
		$primary = self::adult_from_input($posted['primary'] ?? []);
		$primary_input = is_array($posted['primary'] ?? null) ? $posted['primary'] : [];
		$title = sanitize_text_field((string) ($primary_input['title'] ?? ''));
		$primary['title'] = in_array($title, self::TITLES, true) ? $title : '';
		$primary['birthdate'] = sanitize_text_field((string) ($primary_input['birthdate'] ?? ''));

		$additional = [];
		if (is_array($posted['additional'] ?? null)) {
			foreach ($posted['additional'] as $row) {
				$contact = self::adult_from_input($row);
				if (self::has_value($contact)) {
					$additional[] = $contact;
				}
			}
		}

		$children = [];
		if (is_array($posted['children'] ?? null)) {
			foreach ($posted['children'] as $row) {
				$row = is_array($row) ? $row : [];
				$contact = [
					'first_name' => sanitize_text_field((string) ($row['first_name'] ?? '')),
					'last_name'  => sanitize_text_field((string) ($row['last_name'] ?? '')),
					'birthdate'  => sanitize_text_field((string) ($row['birthdate'] ?? '')),
				];
				if (self::has_value($contact)) {
					$children[] = $contact;
				}
			}
		}

		return [
			'primary'               => $primary,
			'spouse'                => self::adult_from_input($posted['spouse'] ?? []),
			'representative'        => self::adult_from_input($posted['representative'] ?? []),
			'sponsor'               => self::adult_from_input($posted['sponsor'] ?? []),
			'additional_applicants' => $additional,
			'minor_children'        => $children,
		];
	}

	/**
	 * @param array<string, mixed> $posted
	 * @return array<string, mixed>
	 */
	private static function business_parties_from_post(array $posted): array {
		$rep_input = is_array($posted['representative'] ?? null) ? $posted['representative'] : [];
		$rep_title = sanitize_text_field((string) ($rep_input['title'] ?? ''));
		$representative = [
			'title'      => in_array($rep_title, self::TITLES, true) ? $rep_title : '',
			'first_name' => sanitize_text_field((string) ($rep_input['first_name'] ?? '')),
			'last_name'  => sanitize_text_field((string) ($rep_input['last_name'] ?? '')),
			'position'   => sanitize_text_field((string) ($rep_input['position'] ?? '')),
			'address'    => sanitize_text_field((string) ($rep_input['address'] ?? '')),
			'email'      => sanitize_text_field((string) ($rep_input['email'] ?? '')),
			'messenger'  => sanitize_text_field((string) ($rep_input['messenger'] ?? '')),
		];

		$company_input = is_array($posted['company'] ?? null) ? $posted['company'] : [];
		$company = [
			'company_name' => sanitize_text_field((string) ($company_input['company_name'] ?? '')),
			'abn'          => sanitize_text_field((string) ($company_input['abn'] ?? '')),
			'address'      => sanitize_text_field((string) ($company_input['address'] ?? '')),
			'messenger'    => sanitize_text_field((string) ($company_input['messenger'] ?? '')),
			'email'        => sanitize_text_field((string) ($company_input['email'] ?? '')),
		];

		return [
			'primary'        => $representative,
			'company'        => $company,
			'representative' => $representative,
		];
	}

	/**
	 * @param mixed $input
	 * @return array<string, string>
	 */
	private static function adult_from_input($input): array {
		$input = is_array($input) ? $input : [];
		$contact = [];
		foreach (self::ADULT_FIELDS as $field) {
			$contact[$field] = sanitize_text_field((string) ($input[$field] ?? ''));
		}

		return $contact;
	}

	/**
	 * @param array<string, string> $contact
	 */
	private static function has_value(array $contact): bool {
		foreach ($contact as $value) {
			if (trim($value) !== '') {
				return true;
			}
		}

		return false;
	}

	/**
	 * A checked party block is part of the agreement, so every field in it is required.
	 *
	 * @param array<string, mixed> $posted
	 */
	private static function included_sections_error(array $posted): ?\WP_Error {
		$include = is_array($posted['include'] ?? null) ? $posted['include'] : [];
		$empty = [];
		$format = [];
		$bad_email = [];
		$bad_date = [];

		foreach (['spouse', 'representative', 'sponsor'] as $key) {
			if (empty($include[$key])) {
				continue;
			}
			$input = is_array($posted[$key] ?? null) ? $posted[$key] : [];
			self::collect_adult_errors($input, $key, $empty, $format, $bad_email);
		}

		if (!empty($include['adult'])) {
			$rows = is_array($posted['additional'] ?? null) ? $posted['additional'] : [];
			if ($rows === []) {
				$empty[] = 'include[adult]';
			}
			foreach ($rows as $index => $row) {
				self::collect_adult_errors(is_array($row) ? $row : [], 'additional[' . $index . ']', $empty, $format, $bad_email);
			}
		}

		if (!empty($include['child'])) {
			$rows = is_array($posted['children'] ?? null) ? $posted['children'] : [];
			if ($rows === []) {
				$empty[] = 'include[child]';
			}
			foreach ($rows as $index => $row) {
				$row = is_array($row) ? $row : [];
				foreach (['first_name', 'last_name', 'birthdate'] as $field) {
					$value = trim((string) ($row[$field] ?? ''));
					$name = 'children[' . $index . '][' . $field . ']';
					if ($value === '') {
						$empty[] = $name;
						continue;
					}
					if ($field === 'birthdate' && !preg_match('/^\d{2}-[A-Za-z]{3}-\d{4}$/', VisaTextBuilder::format_contract_date($value))) {
						$bad_date[] = $name;
						continue;
					}
					if (($field === 'first_name' || $field === 'last_name') && !self::matches_format('name', $value)) {
						$format[] = $name;
					}
				}
			}
		}

		if ($empty !== []) {
			return new \WP_Error('walkin_parties', self::text('parties_incomplete'), ['fields' => array_values(array_merge($empty, $format, $bad_email, $bad_date))]);
		}
		if ($format !== []) {
			return new \WP_Error('walkin_format', self::text('format'), ['fields' => array_values(array_merge($format, $bad_email, $bad_date))]);
		}
		if ($bad_date !== []) {
			return new \WP_Error('walkin_birthdate', self::text('date_invalid'), ['fields' => array_values(array_merge($bad_date, $bad_email))]);
		}
		if ($bad_email !== []) {
			return new \WP_Error('walkin_email', self::text('email_invalid'), ['fields' => $bad_email]);
		}

		return null;
	}

	/**
	 * Company fields are always required. The representative is the signer.
	 *
	 * @param array<string, mixed> $posted
	 */
	private static function business_sections_error(array $posted): ?\WP_Error {
		$empty = [];
		$format = [];
		$bad_email = [];

		$company = is_array($posted['company'] ?? null) ? $posted['company'] : [];
		self::collect_named_errors(
			$company,
			'company',
			[
				'company_name' => 'company',
				'abn'          => 'abn',
				'address'      => 'address',
				'messenger'    => 'phone',
				'email'        => 'email',
			],
			$empty,
			$format,
			$bad_email
		);

		if ($empty !== []) {
			return new \WP_Error('walkin_parties', self::text('company_incomplete'), ['fields' => array_values(array_merge($empty, $format, $bad_email))]);
		}
		if ($format !== []) {
			return new \WP_Error('walkin_format', self::text('business_format'), ['fields' => array_values(array_merge($format, $bad_email))]);
		}
		if ($bad_email !== []) {
			return new \WP_Error('walkin_email', self::text('email_invalid'), ['fields' => $bad_email]);
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, string> $fields
	 * @param array<int, string> $empty
	 * @param array<int, string> $format
	 * @param array<int, string> $bad_email
	 */
	private static function collect_named_errors(array $input, string $prefix, array $fields, array &$empty, array &$format, array &$bad_email): void {
		foreach ($fields as $field => $kind) {
			$value = trim((string) ($input[$field] ?? ''));
			$name = $prefix . '[' . $field . ']';
			if ($value === '') {
				$empty[] = $name;
				continue;
			}
			if ($kind === 'email') {
				if (!is_email($value)) {
					$bad_email[] = $name;
				}
				continue;
			}
			if ($kind !== '' && !self::matches_format($kind, $value)) {
				$format[] = $name;
			}
		}
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<int, string> $empty
	 * @param array<int, string> $format
	 * @param array<int, string> $bad_email
	 */
	private static function collect_adult_errors(array $input, string $prefix, array &$empty, array &$format, array &$bad_email): void {
		foreach (self::ADULT_FIELDS as $field) {
			$value = trim((string) ($input[$field] ?? ''));
			$name = $prefix . '[' . $field . ']';
			if ($value === '') {
				$empty[] = $name;
				continue;
			}
			if ($field === 'email') {
				if (!is_email($value)) {
					$bad_email[] = $name;
				}
				continue;
			}
			$kind = self::FIELD_FORMAT[$field] ?? '';
			if ($kind !== '' && !self::matches_format($kind, $value)) {
				$format[] = $name;
			}
		}
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<int, string>
	 */
	private static function invalid_format_names(array $input, string $prefix): array {
		$names = [];
		foreach (self::FIELD_FORMAT as $field => $kind) {
			$value = trim((string) ($input[$field] ?? ''));
			if ($value === '' || self::matches_format($kind, $value)) {
				continue;
			}
			$names[] = $prefix . '[' . $field . ']';
		}

		return $names;
	}

	private static function matches_format(string $kind, string $value): bool {
		$pattern = self::FORMAT_RULES[$kind] ?? '';
		if ($pattern === '') {
			return true;
		}

		if (preg_match('~' . $pattern . '~', $value) !== 1) {
			return false;
		}
		if ($kind === 'abn') {
			$digits = preg_replace('/\D/', '', $value);
			return strlen((string) $digits) === 11;
		}
		if ($kind !== 'phone') {
			return true;
		}

		$digits = preg_replace('/\D/', '', $value);

		return strlen((string) $digits) >= 7 && strlen((string) $digits) <= 15;
	}

	/**
	 * @param array<string, string> $primary
	 * @return array<string, string>|\WP_Error
	 */
	/**
	 * @param array<string, mixed> $parties
	 * @return array<string, string>|\WP_Error
	 */
	private static function signer_from_business_representative(array $parties) {
		$representative = is_array($parties['representative'] ?? null) ? $parties['representative'] : [];
		$first = trim((string) ($representative['first_name'] ?? ''));
		$last = trim((string) ($representative['last_name'] ?? ''));
		$title = trim((string) ($representative['title'] ?? ''));
		$email = trim((string) ($representative['email'] ?? ''));
		$phone = trim((string) ($representative['messenger'] ?? ''));
		$address = trim((string) ($representative['address'] ?? ''));
		$position = trim((string) ($representative['position'] ?? ''));

		$missing = [];
		foreach ([
			'title'      => 'representative[title]',
			'first_name' => 'representative[first_name]',
			'last_name'  => 'representative[last_name]',
			'position'   => 'representative[position]',
			'address'    => 'representative[address]',
			'email'      => 'representative[email]',
			'messenger'  => 'representative[messenger]',
		] as $key => $name) {
			if (trim((string) ($representative[$key] ?? '')) === '') {
				$missing[] = $name;
			}
		}
		if ($title !== '' && !in_array($title, self::TITLES, true)) {
			$missing[] = 'representative[title]';
		}

		$format = [];
		foreach ([
			'first_name' => 'name',
			'last_name'  => 'name',
			'position'   => 'position',
			'address'    => 'address',
			'messenger'  => 'phone',
		] as $field => $kind) {
			$value = trim((string) ($representative[$field] ?? ''));
			if ($value !== '' && !self::matches_format($kind, $value)) {
				$format[] = 'representative[' . $field . ']';
			}
		}
		$email_fields = ($email !== '' && !is_email($email)) ? ['representative[email]'] : [];

		if ($missing !== []) {
			return new \WP_Error('walkin_incomplete', self::text('business_incomplete'), ['fields' => array_values(array_merge($missing, $format, $email_fields))]);
		}
		if ($format !== []) {
			return new \WP_Error('walkin_format', self::text('business_format'), ['fields' => array_values(array_merge($format, $email_fields))]);
		}
		if ($email_fields !== []) {
			return new \WP_Error('walkin_email', self::text('email_invalid'), ['fields' => $email_fields]);
		}

		return [
			'billing_first_name' => $first,
			'billing_last_name'  => $last,
			'billing_title'      => $title,
			'billing_birthdate'  => '',
			'billing_email'      => $email,
			'billing_phone'      => $phone,
			'billing_address_1'  => $address,
			'billing_city'       => $position !== '' ? $position : 'N/A',
			'billing_state'      => 'N/A',
			'billing_postcode'   => 'N/A',
			'billing_country'    => 'N/A',
		];
	}

	private static function signer_from_primary(array $primary) {
		$first = trim((string) ($primary['first_name'] ?? ''));
		$last = trim((string) ($primary['last_name'] ?? ''));
		$title = trim((string) ($primary['title'] ?? ''));
		$email = trim((string) ($primary['email'] ?? ''));
		$phone = trim((string) ($primary['messenger'] ?? ''));
		$address = trim((string) ($primary['address'] ?? ''));
		$city = trim((string) ($primary['city_region'] ?? ''));
		$postcode = trim((string) ($primary['postcode'] ?? ''));
		$country = trim((string) ($primary['country'] ?? ''));
		$birthdate = VisaTextBuilder::format_contract_date(trim((string) ($primary['birthdate'] ?? '')));

		$missing = [];
		foreach ([
			'title'       => 'primary[title]',
			'first_name'  => 'primary[first_name]',
			'last_name'   => 'primary[last_name]',
			'address'     => 'primary[address]',
			'city_region' => 'primary[city_region]',
			'postcode'    => 'primary[postcode]',
			'country'     => 'primary[country]',
			'email'       => 'primary[email]',
			'messenger'   => 'primary[messenger]',
			'birthdate'   => 'primary[birthdate]',
		] as $key => $name) {
			if (trim((string) ($primary[$key] ?? '')) === '') {
				$missing[] = $name;
			}
		}
		$format = self::invalid_format_names($primary, 'primary');
		$email_fields = ($email !== '' && !is_email($email)) ? ['primary[email]'] : [];
		$date_fields = (trim((string) ($primary['birthdate'] ?? '')) !== '' && !preg_match('/^\d{2}-[A-Za-z]{3}-\d{4}$/', $birthdate)) ? ['primary[birthdate]'] : [];
		if ($missing !== []) {
			return new \WP_Error('walkin_incomplete', self::text('incomplete'), ['fields' => array_values(array_merge($missing, $format, $email_fields, $date_fields))]);
		}
		if ($format !== []) {
			return new \WP_Error('walkin_format', self::text('format'), ['fields' => array_values(array_merge($format, $email_fields, $date_fields))]);
		}
		if ($date_fields !== []) {
			return new \WP_Error('walkin_birthdate', self::text('birthdate_invalid'), ['fields' => array_values(array_merge($date_fields, $email_fields))]);
		}
		if ($email_fields !== []) {
			return new \WP_Error('walkin_email', self::text('email_invalid'), ['fields' => $email_fields]);
		}

		return [
			'billing_first_name' => $first,
			'billing_last_name'  => $last,
			'billing_title'      => $title,
			'billing_birthdate'  => $birthdate,
			'billing_email'      => $email,
			'billing_phone'      => $phone,
			'billing_address_1'  => $address,
			'billing_city'       => $city,
			'billing_state'      => '',
			'billing_postcode'   => $postcode,
			'billing_country'    => $country,
		];
	}

	private static function title_fields(string $name, string $label, bool $required): void {
		echo '<label>' . esc_html($label) . ($required ? ' *' : '');
		echo '<select name="' . esc_attr($name) . '"' . ($required ? ' required' : '') . '>';
		echo '<option value=""></option>';
		foreach (self::TITLES as $title) {
			echo '<option value="' . esc_attr($title) . '">' . esc_html($title) . '</option>';
		}
		echo '</select>';
		echo '</label>';
	}

	private static function company_fields(): void {
		$labels = self::labels();
		self::input_field('company[company_name]', $labels['company_name'], 'text', true);
		self::input_field('company[abn]', $labels['abn'], 'text', true);
		self::input_field('company[address]', $labels['postal_address'], 'text', true);
		self::input_field('company[messenger]', $labels['telephone'], 'tel', true);
		self::input_field('company[email]', $labels['email'], 'email', true);
	}

	private static function business_representative_fields(): void {
		$labels = self::labels();
		self::title_fields('representative[title]', $labels['title'], true);
		self::input_field('representative[first_name]', $labels['rep_first_name'], 'text', true, $labels['passport']);
		self::input_field('representative[last_name]', $labels['rep_last_name'], 'text', true, $labels['passport']);
		self::input_field('representative[position]', $labels['position'], 'text', true);
		self::input_field('representative[address]', $labels['postal_address'], 'text', true);
		self::input_field('representative[messenger]', $labels['telephone'], 'tel', true);
		self::input_field('representative[email]', $labels['email'], 'email', true);
	}

	private static function adult_fields(string $prefix, bool $required): void {
		$labels = self::labels();
		$types = [
			'first_name'  => 'text',
			'last_name'   => 'text',
			'address'     => 'text',
			'city_region' => 'text',
			'postcode'    => 'text',
			'country'     => 'text',
			'email'       => 'email',
			'messenger'   => 'tel',
		];
		foreach (self::ADULT_FIELDS as $field) {
			self::input_field($prefix . '[' . $field . ']', $labels[$field], $types[$field], $required, $field === 'first_name' || $field === 'last_name' ? $labels['passport'] : '');
		}
	}

	private static function input_field(string $name, string $label, string $type, bool $required, string $placeholder = ''): void {
		$autocomplete = [
			'first_name' => 'given-name',
			'last_name'  => 'family-name',
			'address'    => 'street-address',
			'email'      => 'email',
			'messenger'  => 'tel',
			'birthdate'  => 'bday',
		];
		$field = '';
		if (preg_match('/\[([a-z_]+)\]$/', $name, $match)) {
			$field = $match[1];
		}
		echo '<label>' . esc_html($label) . ($required ? ' *' : '');
		echo '<input type="' . esc_attr($type) . '" name="' . esc_attr($name) . '"';
		if ($placeholder !== '') {
			echo ' placeholder="' . esc_attr($placeholder) . '"';
		}
		if (isset($autocomplete[$field])) {
			echo ' autocomplete="' . esc_attr($autocomplete[$field]) . '"';
		}
		if ($required) {
			echo ' required';
		}
		echo '>';
		echo '</label>';
	}

	private static function repeater(string $name, string $legend, string $add_label, string $remove_label, bool $child): void {
		$labels = self::labels();
		echo '<fieldset class="unosignature-walkin-party" data-unosignature-section="' . esc_attr($name === 'additional' ? 'adult' : 'child') . '" hidden disabled>';
		echo '<legend>' . esc_html($legend) . '</legend>';
		echo '<div class="unosignature-walkin-rows" data-unosignature-rows="' . esc_attr($name) . '">';
		echo '<template>';
		echo '<div class="unosignature-walkin-row">';
		if ($child) {
			self::input_field($name . '[__i__][first_name]', $labels['first_name'], 'text', false, $labels['passport']);
			self::input_field($name . '[__i__][last_name]', $labels['last_name'], 'text', false, $labels['passport']);
			self::input_field($name . '[__i__][birthdate]', $labels['birthdate'], 'date', false);
		} else {
			self::adult_fields($name . '[__i__]', false);
		}
		echo '<button type="button" class="unosignature-walkin-remove">' . esc_html($remove_label) . '</button>';
		echo '</div>';
		echo '</template>';
		echo '<button type="button" class="unosignature-walkin-add">' . esc_html($add_label) . '</button>';
		echo '</div>';
		echo '</fieldset>';
	}

	/**
	 * @return array<int, string>
	 */
	private static function optional_sections(): array {
		return ['spouse', 'representative', 'sponsor', 'adult', 'child'];
	}

	private static function is_agreement_page(\WP_Post $post): bool {
		return self::rule_for_page((int) $post->ID) !== null;
	}

	/**
	 * Rule that lists this page or its WPML translation. First match wins.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function rule_for_page(int $post_id): ?array {
		if ($post_id <= 0) {
			return null;
		}

		foreach (Config::get_template_map() as $entry) {
			if (!is_array($entry) || !Config::rule_uses_visa_fields($entry)) {
				continue;
			}

			foreach ((array) ($entry['page_ids'] ?? []) as $page_id) {
				if (self::page_matches((int) $page_id, $post_id)) {
					return $entry;
				}
			}
		}

		return null;
	}

	private static function page_matches(int $selected, int $current): bool {
		if ($selected <= 0 || $current <= 0) {
			return false;
		}

		if ($selected === $current) {
			return true;
		}

		if (!has_filter('wpml_object_id')) {
			return false;
		}

		$translated = (int) apply_filters('wpml_object_id', $selected, 'page', true);
		if ($translated === $current) {
			return true;
		}

		$default_language = apply_filters('wpml_default_language', null);
		if (!is_string($default_language) || $default_language === '') {
			return false;
		}

		$selected_source = (int) apply_filters('wpml_object_id', $selected, 'page', true, $default_language);
		$current_source = (int) apply_filters('wpml_object_id', $current, 'page', true, $default_language);

		return $selected_source > 0 && $selected_source === $current_source;
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{request_id: string, sign_url: string}|\WP_Error
	 */
	private static function create_and_send(string $api_key, array $payload) {
		$response = wp_remote_post(
			'https://api.firma.dev/functions/v1/signing-request-api/signing-requests',
			[
				'headers' => [
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode($payload),
				'timeout' => 30,
			]
		);

		if (is_wp_error($response)) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		$body = json_decode(wp_remote_retrieve_body($response), true);
		$recipient_id = is_array($body) ? (string) ($body['recipients'][0]['id'] ?? '') : '';
		$request_id = is_array($body) ? (string) ($body['id'] ?? '') : '';

		if ($code >= 400 || $recipient_id === '' || $request_id === '') {
			return new \WP_Error('walkin_create', 'create_failed');
		}

		$sent = uno_send_signing_request($api_key, $request_id);
		if (empty($sent['ok'])) {
			return new \WP_Error('walkin_send', 'send_failed');
		}

		return [
			'request_id' => $request_id,
			'sign_url'   => 'https://app.firma.dev/signing/' . $recipient_id,
		];
	}

	private static function form_token(): string {
		return hash_hmac('sha256', 'unosignature_walkin', wp_salt('auth'));
	}

	private static function token_is_valid(string $token): bool {
		$expected = self::form_token();
		return $token !== '' && hash_equals($expected, $token);
	}

	/**
	 * @param array<int, string> $fields
	 */
	private static function error_response(string $message, int $status, array $fields = []): \WP_REST_Response {
		$body = ['message' => $message];
		if ($fields !== []) {
			$body['fields'] = array_values($fields);
		}

		return new \WP_REST_Response($body, $status);
	}

	private static function text(string $key): string {
		$labels = self::labels();
		return (string) ($labels[$key] ?? '');
	}

	/**
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return [
			'primary'            => __('Primary applicant', 'unosignature'),
			'company'            => __('Company', 'unosignature'),
			'others'             => __('Other parties', 'unosignature'),
			'spouse'             => __('Spouse / Partner', 'unosignature'),
			'representative'     => __('Representative', 'unosignature'),
			'sponsor'            => __('Sponsor', 'unosignature'),
			'adult'              => __('Additional applicant (18+)', 'unosignature'),
			'child'              => __('Minor child', 'unosignature'),
			'title'              => __('Title', 'unosignature'),
			'first_name'         => __('First name', 'unosignature'),
			'last_name'          => __('Last name', 'unosignature'),
			'rep_first_name'     => __('Name', 'unosignature'),
			'rep_last_name'      => __('Surname', 'unosignature'),
			'company_name'       => __('Company Name', 'unosignature'),
			'abn'                => __('ABN', 'unosignature'),
			'position'           => __('Position', 'unosignature'),
			'postal_address'     => __('Postal Address', 'unosignature'),
			'telephone'          => __('Telephone/Messenger', 'unosignature'),
			'address'            => __('Address', 'unosignature'),
			'city_region'        => __('City, region', 'unosignature'),
			'postcode'           => __('Postal / ZIP code', 'unosignature'),
			'country'            => __('Country', 'unosignature'),
			'email'              => __('Email', 'unosignature'),
			'messenger'          => __('WhatsApp/Telegram', 'unosignature'),
			'birthdate'          => __('Date of birth', 'unosignature'),
			'passport'           => __('As in the passport, Latin letters', 'unosignature'),
			'add_adult'          => __('Add applicant', 'unosignature'),
			'add_child'          => __('Add child', 'unosignature'),
			'remove'             => __('Remove', 'unosignature'),
			'submit'             => __('Sign agreement', 'unosignature'),
			'preparing'          => __('Preparing the agreement...', 'unosignature'),
			'signed'             => __('The agreement is signed. You can close this page.', 'unosignature'),
			'closed'             => __('The window was closed. Your details are still here. You can sign again.', 'unosignature'),
			'expired'            => __('The form expired. Reload the page and try again.', 'unosignature'),
			'incomplete'         => __('Fill in the primary applicant, including title, name, date of birth, address, email and telephone.', 'unosignature'),
			'parties_incomplete' => __('Fill in every field for the parties you selected.', 'unosignature'),
			'business_incomplete' => __('Fill in the representative, including title, name, surname, position, postal address, telephone and email.', 'unosignature'),
			'company_incomplete' => __('Fill in the company details.', 'unosignature'),
			'email_invalid'      => __('Enter a valid email address.', 'unosignature'),
			'format'             => __('Names and country use Latin letters. Address, city and postcode use Latin letters and digits. Telephone is 7 to 15 digits.', 'unosignature'),
			'business_format'    => __('Company name, position and address use Latin letters and digits. ABN is 11 digits. Telephone is 7 to 15 digits.', 'unosignature'),
			'date_invalid'       => __('Enter a date of birth.', 'unosignature'),
			'birthdate_invalid'  => __('Enter the primary applicant date of birth.', 'unosignature'),
			'not_configured'     => __('The visa agreement is not configured.', 'unosignature'),
			'unavailable'        => __('Signing is temporarily unavailable.', 'unosignature'),
			'declined'           => __('You previously declined this agreement. If you change your mind, you can try signing again after 48 hours.', 'unosignature'),
			'wait'               => __('Please wait a moment and try again.', 'unosignature'),
			'error'              => __('There was an error preparing the agreement. Please try again.', 'unosignature'),
		];
	}

	/**
	 * @param array<string, string> $labels
	 */
	private static function print_script(array $labels): void {
		$settings = [
			'endpoint'  => rest_url('firma/v1/walkin-signing'),
			'preparing'     => $labels['preparing'],
			'signed'        => $labels['signed'],
			'closed'        => $labels['closed'],
			'declined'      => $labels['declined'],
			'incomplete'    => $labels['incomplete'],
			'parties_incomplete' => $labels['parties_incomplete'],
			'business_incomplete' => $labels['business_incomplete'],
			'company_incomplete' => $labels['company_incomplete'],
			'email_invalid' => $labels['email_invalid'],
			'format'        => $labels['format'],
			'business_format' => $labels['business_format'],
			'patterns'      => self::FORMAT_RULES,
			'fieldFormat'   => self::FIELD_FORMAT,
			'error'         => $labels['error'],
		];
		?>
		<style>
			.unosignature-walkin { max-width: 720px; }
			@media (min-width: 960px) {
				.unosignature-walkin { max-width: none; }
				.unosignature-walkin-board {
					display: grid;
					grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
					column-gap: 32px;
					align-items: start;
				}
				.unosignature-walkin-col {
					display: flex;
					flex-direction: column;
					gap: 16px;
					min-width: 0;
				}
				.unosignature-walkin-tiles { display: none; }
				.unosignature-walkin input[type="text"],
				.unosignature-walkin input[type="email"],
				.unosignature-walkin input[type="tel"],
				.unosignature-walkin input[type="date"],
				.unosignature-walkin select { max-width: none; }
			}
			.unosignature-walkin fieldset { border: 1px solid #ddd; margin: 0 0 16px; padding: 16px; }
			@media (min-width: 960px) {
				.unosignature-walkin fieldset { margin-bottom: 0; }
			}
			.unosignature-walkin label { display: block; margin: 12px 0; }
			.unosignature-walkin-toggle { display: block; margin: 8px 0; }
			.unosignature-walkin input[type="text"],
			.unosignature-walkin input[type="email"],
			.unosignature-walkin input[type="tel"],
			.unosignature-walkin input[type="date"],
			.unosignature-walkin select { display: block; width: 100%; max-width: 420px; margin-top: 4px; }
			.unosignature-walkin-row { margin: 0 0 16px; padding-bottom: 8px; border-bottom: 1px solid #eee; }
			.unosignature-walkin-actions { margin-top: 24px; text-align: center; }
			#unosignature-walkin-submit {
				cursor: pointer;
				font-weight: 700;
				letter-spacing: 0.04em;
				padding: 12px 28px;
				text-transform: uppercase;
			}
			.unosignature-walkin-add,
			.unosignature-walkin-remove { cursor: pointer; }
			#unosignature-walkin-status { margin: 16px 0 0; text-align: left; }
			#unosignature-walkin-status:empty { margin: 0; }
			#unosignature-walkin input.is-invalid,
			#unosignature-walkin select.is-invalid {
				border-color: #b00020;
				outline: 1px solid #b00020;
				outline-offset: 0;
			}
			#unosignature-walkin label:has(.is-invalid) { color: #b00020; }
			#unosignature-walkin-status.is-error { color: #b00020; }
			#unosignature-walkin-status.is-success { color: #1b7f3a; font-weight: 700; }
			#unosignature-walkin-status.is-info { color: #666; }
		</style>
		<script>
			(function () {
				const settings = <?php echo wp_json_encode($settings); ?>;
				const form = document.getElementById('unosignature-walkin');
				if (!form) return;
				const status = document.getElementById('unosignature-walkin-status');
				const button = document.getElementById('unosignature-walkin-submit');
				let rowIndex = 0;
				let signed = false;

				const setStatus = function (message, kind) {
					if (!status) return;
					status.textContent = message || '';
					status.className = kind ? 'is-' + kind : '';
				};

				const closeModal = function () {
					const modal = document.getElementById('firma-modal');
					if (modal) modal.remove();
				};

				const showSuccess = function () {
					if (signed) return;
					signed = true;
					closeModal();
					form.querySelectorAll('fieldset, .unosignature-walkin-actions').forEach(function (node) {
						node.hidden = true;
					});
					setStatus(settings.signed, 'success');
				};

				const clearInvalid = function () {
					form.querySelectorAll('.is-invalid').forEach(function (field) {
						field.classList.remove('is-invalid');
						field.removeAttribute('aria-invalid');
					});
				};

				const markInvalid = function (fields) {
					clearInvalid();
					fields.forEach(function (field) {
						field.classList.add('is-invalid');
						field.setAttribute('aria-invalid', 'true');
					});
					if (fields[0]) fields[0].focus();
				};

				const setSectionRequired = function (root, on) {
					root.querySelectorAll('label').forEach(function (label) {
						const mark = label.querySelector('.unosignature-required');
						if (!on) {
							if (mark) mark.remove();
							return;
						}
						if (mark) return;
						const field = label.querySelector('input, select');
						if (!field || field.type === 'checkbox' || field.type === 'button') return;
						const star = document.createElement('span');
						star.className = 'unosignature-required';
						star.textContent = ' *';
						label.insertBefore(star, field);
					});
				};

				const patterns = {};
				Object.keys(settings.patterns || {}).forEach(function (kind) {
					patterns[kind] = new RegExp(settings.patterns[kind]);
				});

				const fieldKind = function (field) {
					const match = field.name && field.name.match(/\[([a-z_]+)\]$/);
					return match ? (settings.fieldFormat[match[1]] || '') : '';
				};

				const valueMatches = function (kind, value) {
					if (!kind || !patterns[kind]) return true;
					if (!patterns[kind].test(value)) return false;
					if (kind === 'abn') return value.replace(/\D/g, '').length === 11;
					if (kind !== 'phone') return true;
					const digits = value.replace(/\D/g, '').length;
					return digits >= 7 && digits <= 15;
				};

				const reject = function (invalid, seen, field, reason) {
					if (seen.has(field)) return;
					seen.add(field);
					field.dataset.reason = reason;
					invalid.push(field);
				};

				const clientInvalidFields = function () {
					const invalid = [];
					const seen = new Set();
					const checkValue = function (field) {
						const value = field.value.trim();
						if (value === '') return;
						const kind = fieldKind(field);
						if (kind && !valueMatches(kind, value)) {
							reject(invalid, seen, field, 'format');
						}
						if (field.type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) {
							reject(invalid, seen, field, 'email');
						}
					};
					form.querySelectorAll('input, select').forEach(function (field) {
						if (field.disabled || field.type === 'hidden' || field.type === 'checkbox') return;
						const value = field.value.trim();
						if (field.required && value === '') reject(invalid, seen, field, 'empty');
						checkValue(field);
					});
					form.querySelectorAll('[data-unosignature-toggle]:checked').forEach(function (toggle) {
						const section = form.querySelector('[data-unosignature-section="' + toggle.getAttribute('data-unosignature-toggle') + '"]');
						if (!section) return;
						const fields = [...section.querySelectorAll('input, select')].filter(function (field) {
							return field.type !== 'hidden' && field.type !== 'checkbox' && field.type !== 'button';
						});
						if (!fields.length) {
							reject(invalid, seen, toggle, 'empty');
							return;
						}
						fields.forEach(function (field) {
							if (field.value.trim() === '') reject(invalid, seen, field, 'empty');
							checkValue(field);
						});
					});
					return invalid;
				};

				form.addEventListener('input', function (event) {
					const field = event.target;
					if (!field.classList || !field.classList.contains('is-invalid')) return;
					const value = field.value.trim();
					if (value === '') return;
					const kind = fieldKind(field);
					if (kind && !valueMatches(kind, value)) return;
					if (field.type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) return;
					field.classList.remove('is-invalid');
					field.removeAttribute('aria-invalid');
				});

				const tiles = form.querySelector('.unosignature-walkin-tiles');
				const leftCol = form.querySelector('[data-col="left"]');
				const rightCol = form.querySelector('[data-col="right"]');
				const sections = [...form.querySelectorAll('[data-unosignature-section]')];
				const wideQuery = window.matchMedia('(min-width: 960px)');

				const placeTiles = function () {
					if (!tiles || !leftCol || !rightCol) return;
					if (!wideQuery.matches) {
						sections.forEach(function (section) {
							if (section.parentElement !== tiles) tiles.appendChild(section);
						});
						return;
					}
					const others = rightCol.querySelector('.unosignature-walkin-others');
					const primary = leftCol.querySelector('.unosignature-walkin-primary');
					sections.forEach(function (section) {
						if (section.hidden) {
							if (section.parentElement !== tiles) tiles.appendChild(section);
							return;
						}
						if (section.parentElement !== rightCol) rightCol.appendChild(section);
					});
					const gap = 16;
					let leftHeight = primary ? primary.offsetHeight : 0;
					let rightHeight = others ? others.offsetHeight : 0;
					const visible = sections.filter(function (section) { return !section.hidden; });
					const plan = visible.map(function (section) {
						const height = section.offsetHeight;
						const useLeft = leftHeight <= rightHeight;
						if (useLeft) leftHeight += gap + height;
						else rightHeight += gap + height;
						return useLeft ? leftCol : rightCol;
					});
					visible.forEach(function (section, index) {
						if (section.parentElement !== plan[index]) plan[index].appendChild(section);
					});
				};

				form.querySelectorAll('[data-unosignature-toggle]').forEach(function (toggle) {
					toggle.addEventListener('change', function () {
						const section = form.querySelector('[data-unosignature-section="' + toggle.getAttribute('data-unosignature-toggle') + '"]');
						if (!section) return;
						section.hidden = !toggle.checked;
						section.disabled = !toggle.checked;
						setSectionRequired(section, toggle.checked);
						if (!toggle.checked) {
							toggle.classList.remove('is-invalid');
							toggle.removeAttribute('aria-invalid');
							section.querySelectorAll('.is-invalid').forEach(function (field) {
								field.classList.remove('is-invalid');
								field.removeAttribute('aria-invalid');
							});
						}
						placeTiles();
					});
				});
				wideQuery.addEventListener('change', placeTiles);
				placeTiles();

				form.querySelectorAll('[data-unosignature-rows]').forEach(function (rows) {
					const template = rows.querySelector('template');
					const add = rows.querySelector('.unosignature-walkin-add');
					if (!template || !add) return;
					add.addEventListener('click', function () {
						const fragment = template.content.cloneNode(true);
						fragment.querySelectorAll('[name]').forEach(function (field) {
							field.name = field.name.replace('__i__', String(rowIndex));
						});
						rowIndex += 1;
						const row = fragment.querySelector('.unosignature-walkin-row');
						const remove = fragment.querySelector('.unosignature-walkin-remove');
						if (remove && row) {
							remove.addEventListener('click', function () {
								row.remove();
							});
						}
						if (row) setSectionRequired(row, true);
						rows.insertBefore(fragment, add);
					});
				});

				const openModal = function (signUrl) {
					const existing = document.getElementById('firma-modal');
					if (existing) existing.remove();
					const modal = document.createElement('div');
					modal.id = 'firma-modal';
					modal.innerHTML = '<div id="firma-overlay" style="position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.8);z-index:999999;"><div style="position:absolute;top:5%;left:5%;width:90%;height:90%;background:#3B3B3B;border-radius:10px;overflow:hidden;"><iframe src="' + signUrl + '" style="width:100%;height:100%;border:0;" title="Sign agreement"></iframe></div></div>';
					document.body.appendChild(modal);
					const overlay = document.getElementById('firma-overlay');
					if (overlay) {
						overlay.addEventListener('click', function (event) {
							if (event.target.id !== 'firma-overlay' || signed) return;
							closeModal();
							setStatus(settings.closed, 'info');
							if (button) button.disabled = false;
						});
					}
				};

				window.addEventListener('message', function (event) {
					if (event.origin !== 'https://app.firma.dev') return;
					const type = event.data && event.data.type;
					if (type === 'signing.completed') {
						showSuccess();
					}
					if (type === 'signing.declined') {
						closeModal();
						setStatus(settings.declined, 'error');
						if (button) button.disabled = false;
					}
					if (type === 'signing.error') {
						closeModal();
						setStatus(settings.error, 'error');
						if (button) button.disabled = false;
					}
				});

				form.addEventListener('submit', async function (event) {
					event.preventDefault();
					if (!button || signed) return;
					const invalid = clientInvalidFields();
					if (invalid.length) {
						markInvalid(invalid);
						const signerPrefix = form.querySelector('[name="representative[first_name]"]') ? 'representative[' : 'primary[';
						const emptyPrimary = invalid.some(function (field) {
							return field.name && field.name.indexOf(signerPrefix) === 0 && field.value.trim() === '';
						});
						const emptyCompany = invalid.some(function (field) {
							return field.name && field.name.indexOf('company[') === 0 && field.value.trim() === '';
						});
						const emptyParty = invalid.some(function (field) {
							const other = field.type === 'checkbox' || (field.name && field.name.indexOf(signerPrefix) !== 0 && field.name.indexOf('company[') !== 0);
							return other && (field.type === 'checkbox' || field.value.trim() === '');
						});
						const badEmail = invalid.some(function (field) {
							return field.dataset.reason === 'email';
						});
						const badFormat = invalid.some(function (field) {
							return field.dataset.reason === 'format';
						});
						let message = form.querySelector('[name^="company["]') ? settings.business_incomplete : settings.incomplete;
						if (!emptyPrimary && emptyCompany) message = settings.company_incomplete;
						else if (!emptyPrimary && emptyParty) message = settings.parties_incomplete;
						else if (!emptyPrimary && !emptyParty && !emptyCompany && badFormat) message = form.querySelector('[name^="company["]') ? settings.business_format : settings.format;
						else if (!emptyPrimary && !emptyParty && !emptyCompany && badEmail) message = settings.email_invalid;
						setStatus(message, 'error');
						button.disabled = false;
						return;
					}
					clearInvalid();
					button.disabled = true;
					setStatus(settings.preparing, 'info');
					try {
						const body = new FormData(form);
						const res = await fetch(settings.endpoint, {
							method: 'POST',
							credentials: 'same-origin',
							body: body
						});
						const data = await res.json().catch(function () { return {}; });
						if (!res.ok || !data.sign_url) {
							const named = Array.isArray(data.fields) ? data.fields.map(function (name) {
								return form.elements[name];
							}).filter(Boolean) : [];
							if (named.length) markInvalid(named);
							setStatus(data.message || settings.error, 'error');
							button.disabled = false;
							return;
						}
						setStatus('', '');
						button.disabled = false;
						openModal(data.sign_url);
					} catch (e) {
						setStatus(settings.error, 'error');
						button.disabled = false;
					}
				});
			}());
		</script>
		<?php
	}
}
