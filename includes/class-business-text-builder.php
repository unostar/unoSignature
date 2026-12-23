<?php
/**
 * Build Firma read-only textarea values for business visa service agreements.
 *
 * The signer is the company representative. Company details go in the
 * sponsor textarea as a single line.
 *
 * @package UnoSignature
 */

namespace UnoSignature;

if (!defined('ABSPATH')) {
	exit;
}

final class BusinessTextBuilder {
	/**
	 * @param array<string, mixed> $parties Parsed business walk-in parties.
	 * @param array<string, mixed> $rule Matched signing agreement rule.
	 * @return array<int, array{template_field_id: string, read_only: bool, read_only_value: string}>
	 */
	public static function build_field_overrides(array $parties, array $rule): array {
		$field_ids = Config::get_visa_firma_fields($rule);
		$overrides = [];

		$company = self::build_company_text($parties);
		if ($company !== '' && $field_ids['sponsor'] !== '') {
			$overrides[] = [
				'template_field_id' => $field_ids['sponsor'],
				'read_only'         => true,
				'read_only_value'   => $company,
			];
		}

		return $overrides;
	}

	/**
	 * @param array<string, mixed> $parties
	 */
	public static function company_has_contact(array $parties): bool {
		$company = is_array($parties['company'] ?? null) ? $parties['company'] : [];
		foreach ($company as $value) {
			if (trim((string) $value) !== '') {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $parties
	 */
	public static function representative_has_contact(array $parties): bool {
		foreach (self::representative_contact($parties) as $value) {
			if (trim((string) $value) !== '') {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $parties
	 * @return array<string, mixed>
	 */
	private static function representative_contact(array $parties): array {
		if (is_array($parties['representative'] ?? null)) {
			return $parties['representative'];
		}

		return is_array($parties['primary'] ?? null) ? $parties['primary'] : [];
	}

	/**
	 * @param array<string, mixed> $parties
	 */
	private static function build_company_text(array $parties): string {
		if (!self::company_has_contact($parties)) {
			return '';
		}

		$company = is_array($parties['company'] ?? null) ? $parties['company'] : [];
		$parts = [];

		$name = trim((string) ($company['company_name'] ?? ''));
		if ($name !== '') {
			$parts[] = $name;
		}

		$abn = trim((string) ($company['abn'] ?? ''));
		if ($abn !== '') {
			$parts[] = 'ABN ' . $abn;
		}

		foreach (['address', 'messenger', 'email'] as $field) {
			$value = trim((string) ($company[$field] ?? ''));
			if ($value !== '') {
				$parts[] = $value;
			}
		}

		return implode(', ', $parts);
	}
}
