<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCP\IUserManager;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Presentation\ExternalGuestMessages;

/**
 * Turns the `attendees` argument into the accounts the Nextcloud scheduler can reach.
 *
 * Internal UIDs are resolved to the e-mail of the account. A free e-mail address from outside is
 * accepted only for an actor holding the `calendar.external` grant (denied by default, checked on the
 * plan and again on confirmation, since both resolve the list): the Nextcloud scheduler then delivers
 * the invitation by iMIP e-mail, exactly as when a person types an external address in the Calendar
 * app, and only when the server sends invitation e-mails. The plan names every external guest and the
 * result reports that switch (imipEnabled), so delivery is never promised. An external guest is marked
 * `external: true` and carries no UID.
 *
 * A UID that does not exist and an account without an e-mail produce the very same message, so a
 * caller cannot probe which accounts exist on the server. An e-mail shaped entry that is not an
 * enabled account with an e-mail is handled the same way in both cases (an external guest with the
 * grant, the same refusal without it), so the two stay indistinguishable. The message does name the UID, because
 * the caller supplied it and needs to know which entry to fix.
 */
final class AttendeeResolver {
	/** Largest accepted guest list. */
	public const MAX_ATTENDEES = 50;

	/** Longest accepted entry: an e-mail address is at most 254 characters (RFC 5321). */
	public const MAX_ENTRY_LENGTH = 254;

	/**
	 * @param IUserManager $users resolves the internal accounts
	 * @param GrantPolicy|null $policy reads the `calendar.external` grant; null refuses external guests
	 */
	public function __construct(private IUserManager $users, private ?GrantPolicy $policy = null) {}

	/**
	 * @param list<string> $uids internal account ids given by the caller
	 * @param string $organizerUid UID of the acting user, who cannot also be a guest
	 * @return list<array{uid:string, email:string, displayName:string, external?:bool}> one entry per accepted guest, in order
	 * @throws CalendarArgumentException when the list is malformed, or a UID cannot be invited
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when the external guest grant cannot be read now
	 */
	public function resolve(array $uids, string $organizerUid): array {
		$uids = array_values($uids);
		if (count($uids) !== count(array_unique($uids))) {
			throw new CalendarArgumentException(CalendarMessages::attendeesInvalid());
		}
		foreach ($uids as $uid) {
			if ($uid === '' || $uid === $organizerUid) {
				throw new CalendarArgumentException(CalendarMessages::attendeeNotFound($uid));
			}
		}
		if ($uids !== [] && count($uids) > self::MAX_ATTENDEES) {
			throw new CalendarArgumentException(CalendarMessages::attendeesInvalid());
		}
		if ($uids !== [] && $this->email($organizerUid) === null) {
			throw self::organizerWithoutEmail();
		}
		$resolved = [];
		$seen = [strtolower((string)$this->email($organizerUid)) => true];
		foreach ($uids as $uid) {
			$email = $this->email($uid);
			if ($email === null) {
				$external = self::address($uid);
				if ($external === null || isset($seen[strtolower($external)])) {
					throw new CalendarArgumentException(CalendarMessages::attendeeNotFound($uid));
				}
				if (!$this->externalGranted($organizerUid)) {
					throw new CalendarArgumentException(ExternalGuestMessages::notGranted($uid));
				}
				$seen[strtolower($external)] = true;
				$resolved[] = ['uid' => '', 'email' => $external, 'displayName' => $external, 'external' => true];
				continue;
			}
			$seen[strtolower($email)] = true;
			$user = $this->users->get($uid);
			$resolved[] = ['uid' => $uid, 'email' => $email, 'displayName' => $user?->getDisplayName() ?: $uid];
		}
		return $resolved;
	}

	/**
	 * @param string $uid UID of the acting user, who cannot also be a guest
	 * @return array{email:string, displayName:string} the acting account, ready to be the ORGANIZER
	 * @throws CalendarArgumentException when the account has no usable e-mail
	 */
	public function organizer(string $uid): array {
		$email = $this->email($uid);
		if ($email === null) {
			throw self::organizerWithoutEmail();
		}
		$user = $this->users->get($uid);
		return ['email' => $email, 'displayName' => $user?->getDisplayName() ?: $uid];
	}

	/**
	 * The refusal carries its fixed text as the rule, so the client learns why instead of a bare "Invalid arguments". It
	 * names no argument (the cause is the caller's own account) and nothing of any other account.
	 *
	 * @return CalendarArgumentException the refusal of guests for an organizer without an e-mail
	 */
	private static function organizerWithoutEmail(): CalendarArgumentException {
		return new CalendarArgumentException(CalendarMessages::organizerWithoutEmail(), '', CalendarMessages::organizerWithoutEmail());
	}

	/**
	 * @param string $entry attendee entry that is not an invitable account
	 * @return string|null the trimmed entry when it is a valid e-mail address, otherwise null
	 */
	private static function address(string $entry): ?string {
		$address = trim($entry);
		if (strlen($address) > self::MAX_ENTRY_LENGTH || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
			return null;
		}
		return $address;
	}

	/**
	 * @param string $uid acting user
	 * @return bool whether the actor holds `calendar.external`; false without a policy
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when the grant cannot be read now
	 */
	private function externalGranted(string $uid): bool {
		return $this->policy !== null && $this->policy->granted($uid, 'calendar', 'external');
	}

	/**
	 * @param string $uid account id
	 * @return string|null the account e-mail, or null when it is unknown, disabled or has none
	 */
	private function email(string $uid): ?string {
		$user = $this->users->get($uid);
		if ($user === null || !$user->isEnabled()) {
			return null;
		}
		$email = $user->getEMailAddress();
		return is_string($email) && $email !== '' ? $email : null;
	}
}
