<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\GenericDataIndexBundle\Command;

use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\DeploymentReindexScope;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\MappingChangeStrategy;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\CommandAlreadyRunningException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\Deployment\IndexPlan;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Deployment\DeploymentReindexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\EnqueueServiceInterface;
use Pimcore\Console\AbstractCommand;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
final class DeploymentReindexCommand extends AbstractCommand
{
    use LockableTrait;

    private const OPTION_ALL = 'all';

    private const OPTION_DRY_RUN = 'dry-run';

    public function __construct(
        private readonly EnqueueServiceInterface $enqueueService,
        private readonly DeploymentReindexServiceInterface $deploymentReindexService,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this
            ->setName('generic-data-index:deployment:reindex')
            ->setDescription(
                'Updates the indices whose mapping, index settings or data version changed without ' .
                'deleting them. Afterwards the affected items are added into the index queue.'
            )
            ->addOption(
                DeploymentReindexScope::CLASSES->value,
                null,
                InputOption::VALUE_NONE,
                'Check the class definition indices for mapping, index settings and data version changes'
            )
            ->addOption(
                DeploymentReindexScope::FOLDERS->value,
                null,
                InputOption::VALUE_NONE,
                'Check the data object folder index for mapping, index settings and data version changes'
            )
            ->addOption(
                DeploymentReindexScope::ASSETS->value,
                null,
                InputOption::VALUE_NONE,
                'Check the asset index for mapping, index settings and data version changes'
            )
            ->addOption(
                DeploymentReindexScope::DOCUMENTS->value,
                null,
                InputOption::VALUE_NONE,
                'Check the document index for mapping, index settings and data version changes'
            )
            ->addOption(
                self::OPTION_ALL,
                null,
                InputOption::VALUE_NONE,
                'Check all indices for mapping, index settings and data version changes (default without index options)'
            )
            ->addOption(
                self::OPTION_DRY_RUN,
                null,
                InputOption::VALUE_NONE,
                'Print the detected changes and the planned action per index without changing anything'
            )
            ->setHelp(
                'Without index options all indices are checked (like --all), by mapping checksum, index ' .
                'settings and data version.' .
                PHP_EOL .
                'With index options (--classes, --folders, --assets, --documents) only the selected indices ' .
                'are checked. Values that were never stored are stored as the baseline on the first run, ' .
                'without a reindex.'
            );
    }

    /**
     * @throws CommandAlreadyRunningException
     *
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $scopes = $this->getScopes($input);

        if (!$this->lock()) {
            throw new CommandAlreadyRunningException(
                'The command is already running in another process.'
            );
        }

        try {
            return $this->executeForScopes($scopes, (bool) $input->getOption(self::OPTION_DRY_RUN), $output);
        } finally {
            $this->release();
        }
    }

    /**
     * @return DeploymentReindexScope[]
     */
    private function getScopes(InputInterface $input): array
    {
        if ($input->getOption(self::OPTION_ALL)) {
            return DeploymentReindexScope::cases();
        }

        $scopes = array_values(array_filter(
            DeploymentReindexScope::cases(),
            static fn (DeploymentReindexScope $scope) => (bool) $input->getOption($scope->value)
        ));

        // Without index options every index is checked, like with --all.
        return $scopes === [] ? DeploymentReindexScope::cases() : $scopes;
    }

    /**
     * @param DeploymentReindexScope[] $scopes
     */
    private function executeForScopes(array $scopes, bool $dryRun, OutputInterface $output): int
    {
        try {
            $targets = $this->deploymentReindexService->getTargets($scopes);
        } catch (Exception $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        }

        $failed = false;
        $plans = [];
        foreach ($targets as $target) {
            try {
                $plans[] = $this->deploymentReindexService->plan($target);
            } catch (Exception $e) {
                $failed = true;
                $output->writeln(sprintf(
                    '<error>Checking %s failed: %s</error>',
                    $target->getLabel(),
                    $e->getMessage()
                ));
            }
        }

        $this->writePlans($plans, $output);

        if ($dryRun) {
            return $this->finishDryRun($plans, $failed, $output);
        }

        $enqueued = false;
        $baselineStored = false;
        foreach ($plans as $plan) {
            try {
                $enqueued = $this->deploymentReindexService->execute($plan) || $enqueued;
                $baselineStored = $baselineStored || $plan->isBaselineOnly();
            } catch (Exception $e) {
                $failed = true;
                $output->writeln(sprintf(
                    '<error>Updating %s failed: %s</error>',
                    $plan->getTarget()->getLabel(),
                    $e->getMessage()
                ));
            }
        }

        if ($enqueued) {
            $output->writeln('<info>Dispatch queue messages</info>');
            $this->enqueueService->dispatchQueueMessages(true);
        }

        if ($baselineStored) {
            $output->writeln(
                '<comment>Values that were not stored before were stored as the baseline without a reindex. ' .
                'If this deployment also changed the mapping of these indices, run generic-data-index:update:index ' .
                'once; if it changed index_settings, run generic-data-index:reindex once (not covering data object ' .
                'folders).</comment>'
            );
        }

        if ($failed) {
            $output->writeln('<error>Finished with errors - failed indices are retried on the next run</error>');

            return self::FAILURE;
        }

        $output->writeln('<info>Finished</info>');

        return self::SUCCESS;
    }

    /**
     * @param IndexPlan[] $plans
     */
    private function finishDryRun(array $plans, bool $failed, OutputInterface $output): int
    {
        if ($this->plansACopyWithChangedMapping($plans)) {
            $output->writeln(
                $this->deploymentReindexService->getMappingChangeStrategy() === MappingChangeStrategy::COPY
                    ? '<comment>Fields whose old values fail only during the copy are stripped as well; '
                        . 'the log names them.</comment>'
                    : '<comment>With mapping_change_strategy "recreate" the documents are copied as they are: '
                        . 'if their old values do not fit the new mapping, the index is recreated empty and '
                        . 'rebuilt from the database.</comment>'
            );
        }
        $output->writeln('<info>Dry run - nothing changed</info>');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param IndexPlan[] $plans
     */
    private function plansACopyWithChangedMapping(array $plans): bool
    {
        foreach ($plans as $plan) {
            if ($plan->isMappingChanged() && !$plan->isIndexMissing()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param IndexPlan[] $plans
     */
    private function writePlans(array $plans, OutputInterface $output): void
    {
        $table = new Table($output);
        $table->setHeaders(['Index', 'Detected', 'Action']);
        foreach ($plans as $plan) {
            $table->addRow([
                $plan->getTarget()->getLabel(),
                implode(', ', $plan->getReasons()) ?: '-',
                $plan->getActionLabel(),
            ]);
        }
        $table->render();
    }
}
