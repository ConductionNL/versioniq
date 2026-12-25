<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Command;

use OCA\Versioniq\Service\Source\CatalogueCache;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ versioniq:appstore:clear-cache [app]`: drops the cached App Store
 * payload of one app, or the whole cache, so the next listing reads the
 * store afresh instead of waiting out the hour.
 *
 * @psalm-api
 */
class ClearAppStoreCache extends Command {
	public function __construct(
		private CatalogueCache $cache,
	) {
		parent::__construct();
	}

	/**
	 * @spec openspec/specs/version-management/spec.md
	 */
	protected function configure(): void {
		$this
			->setName('versioniq:appstore:clear-cache')
			->setDescription('Forget the cached App Store catalogue, for one app or all of them')
			->addArgument('app', InputArgument::OPTIONAL, 'The app whose cached payload to forget; all apps when omitted.');
	}

	/**
	 * @spec openspec/specs/version-management/spec.md
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		/** @var string|null $app */
		$app = $input->getArgument('app');
		$app = is_string($app) && $app !== '' ? $app : null;
		$removed = $this->cache->clear($app);
		$output->writeln('Removed ' . $removed . ' cached App Store file(s)' . ($app !== null ? ' for ' . $app : '') . '.');

		return 0;
	}
}
