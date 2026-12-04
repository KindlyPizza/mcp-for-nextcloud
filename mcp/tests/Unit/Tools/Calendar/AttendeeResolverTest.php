<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

final class AttendeeResolverTest extends TestCase {
	/** @return void */
	public function testResolvesInternalUidsToTheAccountEmail(): void {
		$attendees = $this->resolver()->resolve(['bob', 'carla'], 'alice');

		self::assertSame(
			[['uid' => 'bob', 'email' => 'bob@example.invalid', 'displayName' => 'Roberto Almeida'],
			['uid' => 'carla', 'email' => 'carla@example.invalid', 'displayName' => 'Carla Dias']],
			$attendees,
		);
	}

	/** @return void */
	public function testExistingInternalUidsMayContainAtSignsAndSpaces(): void {
		$users = $this->users();
		foreach (['bob@example.invalid', 'Bob Silva'] as $uid) {
			$users[$uid] = $this->user($uid, $uid, 'account-address@example.invalid', true);
		}
		$resolved = $this->resolverWith($users)->resolve(['bob@example.invalid', 'Bob Silva'], 'alice');
		self::assertSame(['bob@example.invalid', 'Bob Silva'], array_column($resolved, 'uid'));
		self::assertSame(['account-address@example.invalid', 'account-address@example.invalid'], array_column($resolved, 'email'));
	}

	/** @return void */
	public function testEveryRefusalNamesTheUidSoTheCallerCanFixIt(): void {
		foreach ([
			'ghost' => 'ghost',
			'disabled' => 'disabled',
			'noemail' => 'noemail',
			'alice' => 'alice',
		] as $label => $uid) {
			try {
				$this->resolver()->resolve([$uid], 'alice');
				self::fail('Expected the attendee to be refused: ' . $label);
			} catch (CalendarArgumentException $exception) {
				self::assertStringContainsString($uid, $exception->getMessage());
			}
		}
	}

	/** @return void */
	public function testUnknownAndEmailLessAccountsAreIndistinguishable(): void {
		$messages = [];
		foreach (['ghost', 'noemail'] as $uid) {
			try {
				$this->resolver()->resolve([$uid], 'alice');
			} catch (CalendarArgumentException $exception) {
				$messages[$uid] = str_replace($uid, '%s', $exception->getMessage());
			}
		}

		self::assertCount(2, $messages);
		self::assertSame($messages['ghost'], $messages['noemail'], 'the message must not reveal whether the account exists');
	}

	/** @return void */
	public function testTheOrganizerMustHaveAnEmailWhenThereAreAttendees(): void {
		$resolver = $this->resolver(['alice' => null]);

		try {
			$resolver->resolve(['bob'], 'alice');
			self::fail('Expected the organizer without e-mail to be refused.');
		} catch (CalendarArgumentException $exception) {
			self::assertStringContainsString('email', $exception->getMessage());
		}
	}

	/** @return void */
	public function testTheOrganizerNeedsNoEmailWithoutAttendees(): void {
		self::assertSame([], $this->resolver(['alice' => null])->resolve([], 'alice'));
	}

	/** @return void */
	public function testAnEmptyListMeansNoGuests(): void {
		// In update an empty list is how the caller removes every guest, so it is not an error.
		self::assertSame([], $this->resolver()->resolve([], 'alice'));
	}

	/** @return array<string, array{0: list<string>}> */
	public static function invalidLists(): array {
		return [
			'too many' => [array_map(static fn (int $i): string => 'u' . $i, range(1, 51))],
			'repeated' => [['bob', 'bob']],
			'empty uid' => [['']],
			'looks like an email' => [['bob@example.invalid']],
		];
	}

	/** @dataProvider invalidLists */
	public function testTheListItselfIsValidated(array $uids): void {
		$this->expectException(CalendarArgumentException::class);
		$this->resolver()->resolve($uids, 'alice');
	}

	/** @return void */
	public function testTheAcceptedRangeBoundaryIsFifty(): void {
		$users = $this->users();
		$uids = [];
		for ($i = 1; $i <= AttendeeResolver::MAX_ATTENDEES; $i++) {
			$uid = 'u' . $i;
			$uids[] = $uid;
			$users[$uid] = $this->user($uid, $uid, $uid . '@example.invalid', true);
		}

		$resolved = $this->resolverWith($users)->resolve($uids, 'alice');

		self::assertCount(AttendeeResolver::MAX_ATTENDEES, $resolved);
	}

	/** @return void */
	public function testExternalAddressesNeedTheExternalGrant(): void {
		foreach ([null, $this->policy(false)] as $policy) {
			try {
				(new AttendeeResolver($this->usersManager($this->users()), $policy))->resolve(['guest@example.org'], 'alice');
				self::fail('Expected the external address to be refused without calendar.external.');
			} catch (CalendarArgumentException $exception) {
				self::assertStringContainsString('guest@example.org', $exception->getMessage());
				self::assertStringContainsString('calendar.external', $exception->getMessage());
			}
		}
	}

	/** @return void */
	public function testTheGrantIsReadForTheActorAndOnlyWhenAnAddressNeedsIt(): void {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->expects(self::once())->method('granted')->with('alice', 'calendar', 'external')->willReturn(true);
		$resolver = new AttendeeResolver($this->usersManager($this->users()), $policy);

		self::assertCount(1, $resolver->resolve(['bob'], 'alice'), 'an account-only list never reads the grant');
		self::assertCount(1, $resolver->resolve(['guest@example.org'], 'alice'));
	}

	/** @return void */
	public function testAnUnreadablePolicyIsNotAnAllow(): void {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willThrowException(new PolicyUnavailable('policy unavailable'));

		$this->expectException(PolicyUnavailable::class);
		(new AttendeeResolver($this->usersManager($this->users()), $policy))->resolve(['guest@example.org'], 'alice');
	}

	/** @return void */
	public function testExternalAddressesAreInvitedWithTheGrant(): void {
		$resolved = $this->externalResolver()->resolve(['bob', ' guest@example.org '], 'alice');

		self::assertSame(
			[['uid' => 'bob', 'email' => 'bob@example.invalid', 'displayName' => 'Roberto Almeida'],
			['uid' => '', 'email' => 'guest@example.org', 'displayName' => 'guest@example.org', 'external' => true]],
			$resolved,
		);
	}

	/** @return void */
	public function testAnExistingAccountWinsOverAnExternalAddress(): void {
		$users = $this->users();
		$users['bob@example.invalid'] = $this->user('bob@example.invalid', 'Bob Silva', 'account-address@example.invalid', true);
		$resolved = (new AttendeeResolver($this->usersManager($users), $this->policy(true)))->resolve(['bob@example.invalid'], 'alice');

		self::assertSame('bob@example.invalid', $resolved[0]['uid']);
		self::assertArrayNotHasKey('external', $resolved[0]);
	}

	/** @return array<string, array{0: list<string>}> */
	public static function invalidExternalLists(): array {
		return [
			'not an address' => [['not an address']],
			'the organizer by e-mail' => [['alice@example.invalid']],
			'the organizer in other case' => [['ALICE@example.invalid']],
			'repeated in other case' => [['guest@example.org', 'GUEST@example.org']],
			'too long' => [[str_repeat('a', 64) . '@' . str_repeat('b', 190) . '.org']],
			'still no plain uid typo' => [['ghost']],
		];
	}

	/** @dataProvider invalidExternalLists */
	public function testExternalEntriesAreStillValidated(array $entries): void {
		$this->expectException(CalendarArgumentException::class);
		$this->externalResolver()->resolve($entries, 'alice');
	}

	/** @return void */
	public function testEmailShapedMissingAndEmailLessAccountsLookTheSame(): void {
		$users = $this->users();
		$users['quiet@example.org'] = $this->user('quiet@example.org', 'Quiet', null, true);
		foreach ([true, false] as $granted) {
			$resolver = new AttendeeResolver($this->usersManager($users), $this->policy($granted));
			$outcomes = [];
			foreach (['ghost@example.org', 'quiet@example.org'] as $entry) {
				try {
					$outcomes[] = 'invited:' . ($resolver->resolve([$entry], 'alice')[0]['external'] ? 'external' : 'account');
				} catch (CalendarArgumentException $exception) {
					$outcomes[] = 'refused:' . str_replace($entry, '%s', $exception->getMessage());
				}
			}
			self::assertSame($outcomes[0], $outcomes[1], 'an account without e-mail must not be told apart from a missing one');
		}
	}

	/** @return AttendeeResolver */
	private function externalResolver(): AttendeeResolver {
		return new AttendeeResolver($this->usersManager($this->users()), $this->policy(true));
	}

	/**
	 * @param bool $granted whether calendar.external is granted
	 * @return GrantPolicy
	 */
	private function policy(bool $granted): GrantPolicy {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturnCallback(static fn (string $uid, string $module, string $operation): bool => $granted && $module === 'calendar' && $operation === 'external');
		return $policy;
	}

	/**
	 * @param array<string, IUser> $users accounts by uid
	 * @return AttendeeResolver
	 */
	private function resolverWith(array $users): AttendeeResolver {
		return new AttendeeResolver($this->usersManager($users));
	}

	/**
	 * @param array<string, string|null> $overrides email per uid; null means no e-mail at all
	 * @return AttendeeResolver
	 */
	private function resolver(array $overrides = []): AttendeeResolver {
		return new AttendeeResolver($this->usersManager($this->users($overrides)));
	}

	/**
	 * @param array<string, string|null> $overrides email per uid; null means no e-mail at all
	 * @return array<string, IUser>
	 */
	private function users(array $overrides = []): array {
		$accounts = [
			'alice' => ['Alice Silva', 'alice@example.invalid', true],
			'bob' => ['Roberto Almeida', 'bob@example.invalid', true],
			'carla' => ['Carla Dias', 'carla@example.invalid', true],
			'disabled' => ['Desligada', 'disabled@example.invalid', false],
			'noemail' => ['Sem E-mail', null, true],
		];
		$users = [];
		foreach ($accounts as $uid => [$name, $email, $enabled]) {
			if (array_key_exists($uid, $overrides)) {
				$email = $overrides[$uid];
			}
			$users[$uid] = $this->user($uid, (string)$name, $email === null ? null : $email, $enabled);
		}
		return $users;
	}

	/**
	 * @param array<string, IUser> $users accounts by uid
	 * @return IUserManager
	 */
	private function usersManager(array $users): IUserManager {
		$manager = $this->createMock(IUserManager::class);
		$manager->method('get')->willReturnCallback(static fn ($uid) => is_string($uid) ? ($users[$uid] ?? null) : null);
		return $manager;
	}

	/**
	 * @param string $uid user id
	 * @param string|null $displayName display name
	 * @param string|null $email e-mail address
	 * @param bool $enabled whether the account is enabled
	 * @return IUser
	 */
	private function user(string $uid, ?string $displayName, ?string $email, bool $enabled): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($displayName ?? $uid);
		$user->method('getEMailAddress')->willReturn($email);
		$user->method('isEnabled')->willReturn($enabled);
		return $user;
	}
}