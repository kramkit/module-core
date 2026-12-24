<?php
declare(strict_types=1);

namespace KramKit\Core\Console;

use KramKit\Core\Model\CatalogSynchronizer;
use KramKit\Core\Model\InventoryConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

class InventoryCommand extends Command
{
    public function __construct(
        private readonly InventoryConnection $inventory,
        private readonly CatalogSynchronizer $catalog
    ) {
        parent::__construct('kramkit:store:inventory');
    }

    protected function configure(): void
    {
        $this->setDescription('Manage the KramKit store connection and update assessments.')
            ->addArgument('action', InputArgument::REQUIRED, 'status, connect, rotate, disconnect, refresh, or catalog');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = match ($input->getArgument('action')) {
            'status' => $this->status($output),
            'connect', 'rotate' => $this->connect($input, $output),
            'disconnect' => $this->disconnect($output),
            'refresh' => $this->inventory->refresh()['status'],
            'catalog' => $this->catalog->sync()['status'],
            default => 'invalid',
        };
        $output->writeln((string)__('Result: %1', $result));
        return in_array($result, ['ok', 'updated', 'unchanged'], true) ? self::SUCCESS : self::FAILURE;
    }

    private function status(OutputInterface $output): string
    {
        $status = $this->inventory->status();
        $output->writeln((string)__('Connection status: %1', $status['status']));
        if ($status['hostname'] !== null) {
            $output->writeln((string)__('Store hostname: %1', $status['hostname']));
        }
        if ($status['public_key'] !== null) {
            $output->writeln((string)__('Environment public key: %1', $status['public_key']));
            $key = base64_decode($status['public_key'], true);
            if ($key !== false) {
                $output->writeln((string)__('Fingerprint: %1', substr(hash('sha256', $key), 0, 16)));
            }
        }
        if (isset($status['expires_at'])) {
            $output->writeln((string)__('Authorization expires (UTC): %1', gmdate(DATE_ATOM, $status['expires_at'])));
        }
        if (isset($status['received_at'])) {
            $output->writeln((string)__('Last inventory received (UTC): %1', gmdate(DATE_ATOM, $status['received_at'])));
        }
        return $status['status'] === 'unavailable' ? 'unavailable' : 'ok';
    }

    private function connect(InputInterface $input, OutputInterface $output): string
    {
        $status = $this->inventory->status();
        if (!$input->isInteractive()) {
            return 'invalid';
        }
        if ($status['hostname'] === null || $status['public_key'] === null) {
            return 'offline';
        }
        $output->writeln((string)__('Inventory sharing for %1 sends the store hostname, enabled KramKit modules and versions, Magento and PHP versions, PHP extensions, the default storefront theme and relevant Composer package versions.', $status['hostname']));
        $consent = new Question((string)__('Type yes to authorize this sharing: '));
        $helper = $this->getHelper('question');
        if ($helper->ask($input, $output, $consent) !== 'yes') {
            return 'invalid';
        }

        $question = new Question((string)__('Enter the one-time KramKit authorization code: '));
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        $code = $helper->ask($input, $output, $question);
        return is_string($code) ? $this->inventory->connect(trim($code))['status'] : 'invalid';
    }

    private function disconnect(OutputInterface $output): string
    {
        $result = $this->inventory->disconnect();
        if ($result['data']['disconnected'] ?? false) {
            $output->writeln((string)__('Local inventory sharing has stopped and the previous assessments were removed.'));
            if ($result['status'] !== 'ok') {
                $output->writeln((string)__('Revoke the previous authorization in your KramKit workspace.'));
            }
        }
        return $result['status'];
    }
}
