<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Console;

use KramKit\OrderExport\Model\MapperFactory;
use KramKit\OrderExport\Model\ProfileFactory;
use KramKit\OrderExport\Model\Queue;
use KramKit\OrderExport\Model\QueueFactory;
use KramKit\OrderExport\Model\RecipesFactory;
use KramKit\OrderExport\Model\Source\CatalogFactory;
use KramKit\OrderExport\Model\StorageFactory;
use KramKit\OrderExport\Model\WorkerFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ExportCommand extends Command
{
    public function __construct(
        private StorageFactory $storage,
        private ProfileFactory $profile,
        private QueueFactory $queue,
        private WorkerFactory $worker,
        private MapperFactory $mapper,
        private RecipesFactory $recipes,
        private CatalogFactory $catalog,
        private State $state
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:order-export')
            ->setDescription('Manage order export profiles and runs.')
            ->addArgument('action', InputArgument::REQUIRED, 'profiles, recipes, show, validate, import, preview, audit, queue, work, status, health, cleanup, or fields')
            ->addArgument('target', InputArgument::OPTIONAL, 'Profile ID, import JSON file, or fields entity, as appropriate')
            ->addOption('orders', null, InputOption::VALUE_REQUIRED, 'Explicit comma-separated order entity IDs for queue')
            ->addOption('include-delivered', null, InputOption::VALUE_NONE, 'Include delivered rows for explicit --orders only')
            ->setHelp('Use fields without a target to list entities. Use status without a target for all profiles. Import always creates a disabled local profile.');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $action = $input->getArgument('action');
            $target = $input->getArgument('target');
            $orders = $input->getOption('orders');
            $repeat = (bool)$input->getOption('include-delivered');
            if ($repeat && ($action !== 'queue' || $orders === null)) {
                throw new \InvalidArgumentException('Use --include-delivered with queue and explicit --orders.');
            }
            if ($action !== 'queue' && $orders !== null) {
                throw new \InvalidArgumentException('--orders is only valid for queue.');
            }
            switch ($action) {
                case 'profiles':
                    $this->noTarget($target);
                    $this->json($output, $this->storage->create()->profiles());
                    break;
                case 'recipes':
                    $this->noTarget($target);
                    $this->json($output, $this->recipes->create()->all());
                    break;
                case 'show':
                    $this->json($output, $this->storage->create()->profile($this->id($target)));
                    break;
                case 'validate':
                    $profile = $this->storage->create()->profile($this->id($target));
                    $this->profile->create()->validate($profile);
                    $output->writeln('Profile is valid.');
                    break;
                case 'import':
                    $definition = $this->readDefinition($target);
                    $definition['id'] = 0;
                    $definition['revision'] = 0;
                    $definition['enabled'] = false;
                    $definition['actions'] = [];
                    $definition['destination'] = 'local';
                    $saved = $this->storage->create()->save($this->profile->create()->validate($definition), 'cli');
                    $output->writeln('Imported disabled local profile ' . $saved['id'] . '.');
                    break;
                case 'audit':
                    $profile = $this->storage->create()->profile($this->id($target));
                    $audit = $this->mapper->create()->audit($this->profile->create()->validate($profile), [], 0);
                    $this->json($output, $audit);
                    if ($audit['invalid']) {
                        return Command::FAILURE;
                    }
                    break;
                case 'preview':
                    $profile = $this->storage->create()->profile($this->id($target));
                    $this->json($output, $this->mapper->create()->preview($this->profile->create()->validate($profile)));
                    break;
                case 'queue':
                    $ids = $orders === null ? [] : Queue::selection(explode(',', $orders));
                    $job = $this->queue->create()->enqueue($this->id($target), 'cli', $ids, 0, $repeat);
                    $output->writeln('Queued export run ' . $job . '.');
                    break;
                case 'work':
                    $this->noTarget($target);
                    $processed = $this->state->emulateAreaCode(Area::AREA_CRONTAB, fn () => $this->worker->create()->drain());
                    $output->writeln('Processed ' . $processed . ' work step(s).');
                    break;
                case 'health':
                    $this->noTarget($target);
                    $health = $this->storage->create()->health();
                    $this->json($output, $health);
                    if ($health['attention']) {
                        return Command::FAILURE;
                    }
                    break;
                case 'status':
                    $jobs = $this->storage->create()->history($target === null ? 0 : $this->id($target));
                    $fields = array_flip(['job_id', 'profile_id', 'revision', 'status', 'created_at', 'updated_at', 'selected', 'repeat', 'action_types', 'row_count', 'bytes', 'attempts', 'expires_at']);
                    $this->json($output, array_map(static fn (array $job): array => array_intersect_key($job, $fields), $jobs));
                    break;
                case 'cleanup':
                    $this->noTarget($target);
                    $output->writeln('Removed expired files for ' . $this->worker->create()->purge() . ' run(s).');
                    break;
                case 'fields':
                    $catalog = $this->catalog->create();
                    if ($target !== null && !array_key_exists($target, $catalog->entities())) {
                        throw new \InvalidArgumentException('Unknown entity. Run fields without a target to list entities.');
                    }
                    $this->json($output, $target === null ? $catalog->entities() : $catalog->fields($target));
                    break;
                default:
                    throw new \InvalidArgumentException('Unknown action. See --help for available actions.');
            }
            return Command::SUCCESS;
        } catch (LocalizedException | \InvalidArgumentException $e) {
            $output->writeln('Error: ' . $e->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        } catch (\Throwable $e) {
            $output->writeln('Export command failed. Check the application configuration and server logs.', OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
    }

    private function id(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^[0-9]{1,10}$/D', $value) || (int)$value < 1 || (int)$value > 4294967295) {
            throw new \InvalidArgumentException('Provide a valid positive profile ID.');
        }
        return (int)$value;
    }

    private function noTarget(mixed $value): void
    {
        if ($value !== null) {
            throw new \InvalidArgumentException('This action does not accept a target.');
        }
    }

    private function readDefinition(mixed $path): array
    {
        if (!is_string($path) || $path === '' || str_contains($path, '://') || !is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException('Provide a readable local JSON file.');
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \InvalidArgumentException('Cannot read the JSON file.');
        }
        try {
            $contents = stream_get_contents($handle, 1048577);
        } finally {
            fclose($handle);
        }
        if ($contents === false || strlen($contents) > 1048576) {
            throw new \InvalidArgumentException('JSON file must be at most 1 MiB.');
        }
        try {
            $object = json_decode($contents, false, 32, JSON_THROW_ON_ERROR);
            $data = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Invalid JSON definition.');
        }
        if (!$object instanceof \stdClass || !is_array($data)) {
            throw new \InvalidArgumentException('The JSON definition must be an object.');
        }
        return $data;
    }

    private function json(OutputInterface $output, array $value): void
    {
        $output->writeln(json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }
}
