<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Service\Pat\PatResolver;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\SourceBindingStore;
use OCA\Versioniq\Service\Source\SourceTokenView;
use PHPUnit\Framework\TestCase;

/**
 * The Token column of board VqSources's linked sources.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
final class SourceTokenViewTest extends TestCase {
	public function testEachBoundAppGetsTheSharedTokenItsBackgroundReadsUseOrNone(): void {
		$bindings = $this->createMock(SourceBindingStore::class);
		$bindings->method('listBoundAppIds')->willReturn(['pipelinq', 'dossiq', 'keepiq', 'gone']);
		$bindings->method('get')->willReturnMap([
			['pipelinq', SourceBinding::github('ConductionNL', 'pipelinq')],
			['dossiq', SourceBinding::appStore()],
			['keepiq', SourceBinding::release('forgejo', 'beheer', 'keepiq')],
			['gone', null],
		]);
		$pat = new Pat();
		$pat->setId(7);
		$pat->setLabel('ConductionNL lezen');
		$resolver = $this->createMock(PatResolver::class);
		// Background reads run without a uid, so only tokens shared with admins count.
		$resolver->expects($this->exactly(2))->method('findFor')->willReturnCallback(
			static fn (string $forge, string $ownerRepo, ?string $uid): ?Pat => ($uid === null && $forge === 'github' && $ownerRepo === 'ConductionNL/pipelinq') ? $pat : null
		);

		$tokens = (new SourceTokenView($bindings, $resolver))->tokens();

		$this->assertSame([
			'pipelinq' => ['id' => 7, 'label' => 'ConductionNL lezen'],
			'dossiq' => null,
			'keepiq' => null,
			'gone' => null,
		], $tokens);
	}
}
