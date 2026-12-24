<?php
declare(strict_types=1);

namespace KramKit\Core\Console;

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\Core\Model\Connection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

class ConnectionCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly CentralInterface $central
    ) {
        parent::__construct('kramkit:central:connection');
    }

    protected function configure(): void
    {
        $this->setDescription('Manage this environment’s connection to KramKit.')
            ->addArgument('action', InputArgument::REQUIRED, 'status, connect, disconnect, or sync')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Grant chat, support, or inventory.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return match ($input->getArgument('action')) {
            'status' => $this->status($output),
            'connect' => $this->connect($input, $output),
            'disconnect' => $this->disconnect($output),
            'sync' => $this->sync($output),
            default => $this->result($output, 'invalid'),
        };
    }

    private function status(OutputInterface $output): int
    {
        $status = $this->connection->status();
        $output->writeln((string)__('Connection status: %1', $status['status']));
        if ($status['public_key'] !== null) {
            $output->writeln((string)__('Environment public key: %1', $status['public_key']));
        }
        if ($status['status'] === 'connected') {
            $output->writeln((string)__('Installation: %1', $status['installation_id']));
            $output->writeln((string)__('Granted scopes: %1', implode(', ', $status['scopes'])));
            $output->writeln((string)__('Credential expiration in UTC: %1', gmdate(DATE_ATOM, $status['expires_at'])));
            if ($status['inventory_synced_at'] !== null) {
                $output->writeln((string)__('Inventory last sent in UTC: %1', gmdate(DATE_ATOM, $status['inventory_synced_at'])));
            }
        }
        return $status['status'] === 'unavailable' ? self::FAILURE : self::SUCCESS;
    }

    private function connect(InputInterface $input, OutputInterface $output): int
    {
        $scopes = $input->getOption('scope');
        if (!$input->isInteractive() || $scopes === [] || array_diff($scopes, Connection::SCOPES) !== []
            || count($scopes) !== count(array_unique($scopes))
        ) {
            $output->writeln((string)__('Run interactively with at least one unique --scope option from chat, support, and inventory.'));
            return self::INVALID;
        }
        if ($this->connection->status()['public_key'] === null) {
            $output->writeln((string)__('Provision the environment signing key before connecting.'));
            return self::FAILURE;
        }

        foreach ($scopes as $scope) {
            $output->writeln((string)match ($scope) {
                'chat' => __('Chat sends approved messages and the response schema for eligible AI requests.'),
                'support' => __('Support sends approved ticket content, limited module context, and an opaque operator identifier.'),
                'inventory' => __('Inventory sends enabled KramKit module names and verified package versions on schedule.'),
            });
        }

        $question = new Question((string)__('Enter the one-time KramKit authorization code: '));
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        /** @var QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $code = $helper->ask($input, $output, $question);
        if (!is_string($code)) {
            return $this->result($output, 'invalid');
        }
        $result = $this->connection->connect(trim($code), $scopes);
        return $this->result($output, $result['status']);
    }

    private function disconnect(OutputInterface $output): int
    {
        $result = $this->connection->disconnect();
        if ($result['data']['disconnected'] ?? false) {
            $output->writeln((string)__('The local connection was removed.'));
            if ($result['status'] !== 'ok') {
                $output->writeln((string)__('Revoke the previous connection in the KramKit account.'));
            }
        }
        return $this->result($output, $result['status']);
    }

    private function sync(OutputInterface $output): int
    {
        $result = $this->central->sync();
        if ($result['version'] !== null) {
            $output->writeln((string)__('Locally available catalog version: %1', $result['version']));
        }
        return $this->result($output, $result['status']);
    }

    private function result(OutputInterface $output, string $status): int
    {
        $output->writeln((string)__('Result: %1', $status));
        return in_array($status, ['ok', 'updated', 'unchanged'], true) ? self::SUCCESS : self::FAILURE;
    }
}
