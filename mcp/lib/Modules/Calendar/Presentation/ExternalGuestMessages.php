<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Wording of external e-mail guests (`calendar.external`): the refusal without the grant and the plan warning. */
final class ExternalGuestMessages {
	/** Prevents instantiation of the static wording. */
	private function __construct() {
	}

	/**
	 * @param string $entry e-mail address that is not an invitable account
	 * @return string translated refusal when the actor lacks calendar.external
	 */
	public static function notGranted(string $entry): string {
		return Translator::t('attendee \'%s\' is not an account of this server. Inviting external e-mail addresses requires the calendar.external permission of this app. Ask an administrator.', [$entry]);
	}

	/**
	 * Names every external guest of a plan, so the person sees who is contacted outside the server before saying yes.
	 *
	 * @param list<array{uid:string, email:string, displayName:string, external?:bool}> $guests resolved guests
	 * @return array{type:string, message:string}|null the `external` warning, or null without external guests
	 */
	public static function warning(array $guests): ?array {
		$addresses = array_column(array_filter($guests, static fn (array $g): bool => !empty($g['external'])), 'email');
		return $addresses === [] ? null : ['type' => 'external', 'message' => Translator::t('%s will be invited by e-mail outside this server. The e-mail is sent only if this server sends invitation e-mails, and delivery is not confirmed. Later changes or a cancellation send further e-mails, and a sent invitation cannot be recalled.', [PlanText::flat(implode(', ', $addresses), 600)])];
	}
}
