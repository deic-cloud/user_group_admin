<?php

declare(strict_types=1);

namespace OCA\UserGroupAdmin\Settings;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

/** Administration → Groups: invitation settings, external collaborators, deleting any group. */
class AdminSection implements IIconSection {
	public function __construct(
		private IL10N         $l,
		private IURLGenerator $urlGenerator,
	) {}

	public function getID(): string {
		return 'groupadmin';
	}

	public function getName(): string {
		return $this->l->t('Groups');
	}

	public function getPriority(): int {
		return 55;
	}

	public function getIcon(): string {
		return $this->urlGenerator->imagePath('core', 'actions/group.svg');
	}
}
