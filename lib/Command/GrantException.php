<?php

declare(strict_types=1);

namespace OCA\UserGroupAdmin\Command;

use OCA\UserGroupAdmin\Service\GroupService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ user_group_admin:grant-exception [<group> <member> <size> | --remove <group> <member>]
 *
 * A member's own grant-folder size, instead of the group's - e.g. a migrated member
 * whose data exceeds it. Without arguments: lists the exceptions. The same as
 * Administration -> Groups -> Grant exceptions.
 */
class GrantException extends Command {
	public function __construct(private GroupService $groups) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('user_group_admin:grant-exception')
			->setDescription('Set, remove or list a member\'s own grant-folder size (instead of the group\'s)')
			->addArgument('group', InputArgument::OPTIONAL, 'Group')
			->addArgument('member', InputArgument::OPTIONAL, 'Member (user ID)')
			->addArgument('size', InputArgument::OPTIONAL, 'Size, e.g. "200 GB"')
			->addOption('remove', null, InputOption::VALUE_NONE, 'Remove the exception: the group\'s size applies again');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$gid = (string)$input->getArgument('group');
		$uid = (string)$input->getArgument('member');
		if ($gid === '') {
			$list = $this->groups->listGrantExceptions();
			if ($list === []) {
				$output->writeln('No grant exceptions.');
			}
			foreach ($list as $e) {
				$output->writeln(sprintf('%s  %s  %s (group: %s)', $e['gid'], $e['uid'], $e['size'], $e['group_size']));
			}
			return 0;
		}
		$size = $input->getOption('remove') ? '' : (string)$input->getArgument('size');
		if ($uid === '' || ($size === '' && !$input->getOption('remove'))) {
			$output->writeln('<error>Give group, member and size - or --remove with group and member.</error>');
			return 1;
		}
		try {
			$this->groups->setGrantException($gid, $uid, $size);
		} catch (\RuntimeException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
		$output->writeln($size === '' ? "{$uid} in {$gid}: the group's size applies again" : "{$uid} in {$gid}: {$size}");
		return 0;
	}
}
