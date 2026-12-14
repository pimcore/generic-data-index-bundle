<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Functional\Command;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Command\DeploymentReindexCommand;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\DeploymentReindexScope;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\MappingChangeStrategy;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\Deployment\IndexPlan;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\Deployment\IndexState;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\Deployment\IndexStateTarget;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Deployment\DeploymentReindexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\EnqueueServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class DeploymentReindexCommandTest extends Unit
{
    /**
     * @var \Pimcore\Bundle\GenericDataIndexBundle\Tests\IndexTester
     */
    protected $tester;

    protected function _before(): void
    {
        // The command iterates all class definitions; the functional suite provisions
        // several, so the loop body is guaranteed to run.
        $this->assertNotEmpty(
            (new ClassDefinition\Listing())->load(),
            'Precondition failed: no class definitions available in the test environment'
        );
    }

    /**
     * When reindexing a class definition fails, the deployment pipeline must see a
     * non-zero exit code instead of silently continuing with a stale index.
     */
    public function testReturnsFailureWhenClassDefinitionReindexThrows(): void
    {
        $class = (new ClassDefinition\Listing())->load()[0];
        $deploymentReindexService = $this->makeEmpty(DeploymentReindexServiceInterface::class, [
            'getTargets' => [IndexStateTarget::forClassDefinition($class)],
            'plan' => fn (IndexStateTarget $target): IndexPlan => $this->changedPlan($target),
            'execute' => static function (): bool {
                throw new Exception('OpenSearch reindex failed (simulated 504)');
            },
        ]);
        $enqueueService = $this->makeEmpty(EnqueueServiceInterface::class, [
            'dispatchQueueMessages' => Expected::never(),
        ]);

        $commandTester = new CommandTester(
            new DeploymentReindexCommand($enqueueService, $deploymentReindexService)
        );
        $commandTester->execute([]);

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString('OpenSearch reindex failed (simulated 504)', $commandTester->getDisplay());
    }

    /**
     * Without options, a failing class must not keep the remaining classes from being updated,
     * every failed class must be reported and the run must still fail.
     */
    public function testFailedClassDoesNotStopTheRemainingClasses(): void
    {
        $classes = (new ClassDefinition\Listing())->load();
        $this->assertGreaterThan(1, count($classes), 'Precondition failed: at least two class definitions needed');
        $failingClass = $classes[0];
        $expectedIds = array_map(static fn (ClassDefinition $class): ?string => $class->getId(), $classes);
        $processedIds = [];

        $deploymentReindexService = $this->makeEmpty(DeploymentReindexServiceInterface::class, [
            'getTargets' => array_map(
                static fn (ClassDefinition $class): IndexStateTarget => IndexStateTarget::forClassDefinition($class),
                $classes
            ),
            'plan' => fn (IndexStateTarget $target): IndexPlan => $this->changedPlan($target),
            'execute' => static function (IndexPlan $plan) use ($failingClass, &$processedIds): bool {
                $classDefinition = $plan->getTarget()->getClassDefinition();
                $processedIds[] = $classDefinition?->getId();
                if ($classDefinition?->getId() === $failingClass->getId()) {
                    throw new Exception('copy failed (simulated timeout)');
                }

                return true;
            },
        ]);
        $enqueueService = $this->makeEmpty(EnqueueServiceInterface::class, [
            'dispatchQueueMessages' => Expected::once(),
        ]);

        $commandTester = new CommandTester(
            new DeploymentReindexCommand($enqueueService, $deploymentReindexService)
        );
        $commandTester->execute([]);

        $display = $commandTester->getDisplay();
        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertSame($expectedIds, $processedIds, 'All classes must be processed despite the failure');
        $this->assertStringContainsString(
            sprintf(
                'Updating class %s (%s) failed: copy failed (simulated timeout)',
                $failingClass->getName(),
                $failingClass->getId()
            ),
            $display
        );
        $this->assertStringContainsString('Finished with errors', $display);
    }

    public function testReturnsSuccessWhenNothingChanged(): void
    {
        $deploymentReindexService = $this->makeEmpty(DeploymentReindexServiceInterface::class, [
            'getTargets' => [IndexStateTarget::forScope(DeploymentReindexScope::ASSETS)],
            'plan' => static fn (IndexStateTarget $target): IndexPlan => new IndexPlan(
                $target,
                new IndexState('mapping', 'settings', '1.0'),
                false,
                false,
                false,
                false,
                false,
                []
            ),
            'execute' => false,
        ]);
        $enqueueService = $this->makeEmpty(EnqueueServiceInterface::class, [
            'dispatchQueueMessages' => Expected::never(),
        ]);

        $commandTester = new CommandTester(
            new DeploymentReindexCommand($enqueueService, $deploymentReindexService)
        );
        $commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('skip', $commandTester->getDisplay());
    }

    /**
     * Without index options the command behaves like --all: every index is checked, including the extended
     * checks of the asset, document and folder indices.
     */
    public function testWithoutIndexOptionsAllIndicesAreChecked(): void
    {
        $this->assertSame(DeploymentReindexScope::cases(), $this->scopesRequestedBy([]));
        $this->assertSame(DeploymentReindexScope::cases(), $this->scopesRequestedBy(['--all' => true]));
    }

    public function testIndexOptionsLimitTheCheckedIndices(): void
    {
        $this->assertSame([DeploymentReindexScope::CLASSES], $this->scopesRequestedBy(['--classes' => true]));
        $this->assertSame(
            [DeploymentReindexScope::ASSETS, DeploymentReindexScope::DOCUMENTS],
            $this->scopesRequestedBy(['--assets' => true, '--documents' => true])
        );
    }

    public function testDryRunWithoutIndexOptionsChecksAllIndicesAndChangesNothing(): void
    {
        $scopes = null;
        $deploymentReindexService = $this->makeEmpty(DeploymentReindexServiceInterface::class, [
            'getTargets' => static function (array $requested) use (&$scopes): array {
                $scopes = $requested;

                return [IndexStateTarget::forScope(DeploymentReindexScope::ASSETS)];
            },
            'plan' => fn (IndexStateTarget $target): IndexPlan => $this->changedPlan($target),
            'execute' => Expected::never(),
            'getMappingChangeStrategy' => MappingChangeStrategy::COPY,
        ]);

        $commandTester = new CommandTester(new DeploymentReindexCommand(
            $this->makeEmpty(EnqueueServiceInterface::class, ['dispatchQueueMessages' => Expected::never()]),
            $deploymentReindexService
        ));
        $commandTester->execute(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame(DeploymentReindexScope::cases(), $scopes);
        $this->assertStringContainsString('Dry run - nothing changed', $commandTester->getDisplay());
    }

    /**
     * @param array<string, bool> $input
     *
     * @return DeploymentReindexScope[]
     */
    private function scopesRequestedBy(array $input): array
    {
        $scopes = null;
        $deploymentReindexService = $this->makeEmpty(DeploymentReindexServiceInterface::class, [
            'getTargets' => static function (array $requested) use (&$scopes): array {
                $scopes = $requested;

                return [];
            },
        ]);
        $commandTester = new CommandTester(new DeploymentReindexCommand(
            $this->makeEmpty(EnqueueServiceInterface::class),
            $deploymentReindexService
        ));
        $commandTester->execute($input);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertIsArray($scopes);

        return $scopes;
    }

    private function changedPlan(IndexStateTarget $target): IndexPlan
    {
        return new IndexPlan(
            $target,
            new IndexState('mapping', 'settings', '1.0'),
            false,
            true,
            false,
            false,
            false,
            ['mapping changed']
        );
    }

    /**
     * A failing index must not keep the others from being updated, and the run must still fail.
     */
    public function testFailedIndexDoesNotStopTheOthers(): void
    {
        $assets = IndexStateTarget::forScope(DeploymentReindexScope::ASSETS);
        $documents = IndexStateTarget::forScope(DeploymentReindexScope::DOCUMENTS);
        $deploymentReindexService = $this->makeEmpty(DeploymentReindexServiceInterface::class, [
            'getTargets' => Expected::once(static function (array $scopes) use ($assets, $documents): array {
                self::assertSame([DeploymentReindexScope::ASSETS, DeploymentReindexScope::DOCUMENTS], $scopes);

                return [$assets, $documents];
            }),
            'plan' => static fn (IndexStateTarget $target): IndexPlan => new IndexPlan(
                $target,
                new IndexState('mapping', 'settings', '1.0'),
                false,
                true,
                false,
                false,
                false,
                ['mapping changed']
            ),
            'execute' => Expected::exactly(2, static function (IndexPlan $plan): bool {
                if ($plan->getTarget()->getKey() === 'asset') {
                    throw new Exception('asset reindex failed (simulated)');
                }

                return true;
            }),
        ]);
        $enqueueService = $this->makeEmpty(EnqueueServiceInterface::class, [
            'dispatchQueueMessages' => Expected::once(),
        ]);

        $commandTester = new CommandTester(new DeploymentReindexCommand(
            $enqueueService,
            $deploymentReindexService
        ));
        $commandTester->execute(['--assets' => true, '--documents' => true]);

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString(
            'Updating assets failed: asset reindex failed (simulated)',
            $commandTester->getDisplay()
        );
    }

    /**
     * The dry run lists the fields the mapping diff strips and keeps; fields whose old values fail
     * only during the copy are stripped as well, and the output says so for a planned copy.
     */
    public function testDryRunSaysThatFieldsFailingDuringTheCopyAreStrippedToo(): void
    {
        $plan = static fn (IndexStateTarget $target, bool $indexMissing): IndexPlan => new IndexPlan(
            $target,
            new IndexState('mapping', 'settings', '1.0'),
            $indexMissing,
            true,
            false,
            false,
            false,
            $indexMissing ? ['index missing', 'mapping changed'] : ['mapping changed', 'fields kept in the copy: a']
        );
        $note = 'Fields whose old values fail only during the copy are stripped as well';
        $recreateNote = 'With mapping_change_strategy "recreate" the documents are copied as they are';

        $targets = [IndexStateTarget::forScope(DeploymentReindexScope::ASSETS)];

        $output = $this->dryRunOutput($targets, static fn (IndexStateTarget $t): IndexPlan => $plan($t, false));
        $this->assertStringContainsString($note, $output, 'A copy of an existing index is planned');
        $this->assertStringNotContainsString($recreateNote, $output);

        $output = $this->dryRunOutput($targets, static fn (IndexStateTarget $t): IndexPlan => $plan($t, true));
        $this->assertStringNotContainsString($note, $output, 'A missing index is created, nothing is copied');

        // The default strategy never strips: the dry run must not promise it.
        $output = $this->dryRunOutput(
            $targets,
            static fn (IndexStateTarget $t): IndexPlan => $plan($t, false),
            MappingChangeStrategy::RECREATE
        );
        $this->assertStringContainsString($recreateNote, $output);
        $this->assertStringContainsString('the index is recreated empty and rebuilt from the database', $output);
        $this->assertStringNotContainsString($note, $output);
    }

    /**
     * @param IndexStateTarget[] $targets
     * @param callable(IndexStateTarget): IndexPlan $plan
     */
    private function dryRunOutput(
        array $targets,
        callable $plan,
        MappingChangeStrategy $strategy = MappingChangeStrategy::COPY
    ): string {
        $deploymentReindexService = $this->makeEmpty(DeploymentReindexServiceInterface::class, [
            'getTargets' => $targets,
            'plan' => $plan,
            'execute' => Expected::never(),
            'getMappingChangeStrategy' => $strategy,
        ]);
        $commandTester = new CommandTester(new DeploymentReindexCommand(
            $this->makeEmpty(EnqueueServiceInterface::class, ['dispatchQueueMessages' => Expected::never()]),
            $deploymentReindexService
        ));
        $commandTester->execute(['--all' => true, '--dry-run' => true]);
        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());

        return $commandTester->getDisplay();
    }

    public function testDryRunExecutesNothing(): void
    {
        $deploymentReindexService = $this->makeEmpty(DeploymentReindexServiceInterface::class, [
            'getTargets' => [IndexStateTarget::forScope(DeploymentReindexScope::ASSETS)],
            'plan' => static fn (IndexStateTarget $target): IndexPlan => new IndexPlan(
                $target,
                new IndexState('mapping', 'settings', '1.0'),
                false,
                true,
                false,
                false,
                false,
                ['mapping changed']
            ),
            'execute' => Expected::never(),
            'getMappingChangeStrategy' => MappingChangeStrategy::RECREATE,
        ]);

        $commandTester = new CommandTester(new DeploymentReindexCommand(
            $this->makeEmpty(EnqueueServiceInterface::class, ['dispatchQueueMessages' => Expected::never()]),
            $deploymentReindexService
        ));
        $commandTester->execute(['--all' => true, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('native reindex, rebuild from database', $commandTester->getDisplay());
    }

    public function testFailedCheckDoesNotStopTheOtherIndices(): void
    {
        $deploymentReindexService = $this->makeEmpty(DeploymentReindexServiceInterface::class, [
            'getTargets' => [
                IndexStateTarget::forScope(DeploymentReindexScope::ASSETS),
                IndexStateTarget::forScope(DeploymentReindexScope::DOCUMENTS),
            ],
            'plan' => static function (IndexStateTarget $target): IndexPlan {
                if ($target->getKey() === 'asset') {
                    throw new Exception('mapping extraction failed (simulated)');
                }

                return new IndexPlan($target, new IndexState('m', 's', '1.0'), false, false, false, true, false, []);
            },
            'execute' => Expected::once(static function (IndexPlan $plan): bool {
                self::assertSame('document', $plan->getTarget()->getKey());

                return true;
            }),
        ]);

        $commandTester = new CommandTester(new DeploymentReindexCommand(
            $this->makeEmpty(EnqueueServiceInterface::class),
            $deploymentReindexService
        ));
        $commandTester->execute(['--assets' => true, '--documents' => true]);

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString(
            'Checking assets failed: mapping extraction failed (simulated)',
            $commandTester->getDisplay()
        );
    }
}
