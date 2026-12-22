<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Listeners;

use OCP\Config\IUserConfig;
use OCP\Config\ValueType;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserManager;
use OCP\User\Events\UserDeletedEvent;

/**
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedManagerCleanupListener implements IEventListener {
	public function __construct(
		private IUserConfig $userConfig,
		private IUserManager $userManager,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof UserDeletedEvent)) {
			return;
		}

		$deletedUid = $event->getUser()->getUID();
		foreach ($this->userConfig->getValuesByUsers('settings', 'manager', ValueType::ARRAY) as $uid => $managerUids) {
			if (!in_array($deletedUid, $managerUids, true)) {
				continue;
			}

			$remainingManagerUids = array_values(array_filter(
				$managerUids,
				static fn (mixed $managerUid): bool => $managerUid !== $deletedUid,
			));
			$this->userManager->get((string)$uid)?->setManagerUids($remainingManagerUids);
		}
	}
}
