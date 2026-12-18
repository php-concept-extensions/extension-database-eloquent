<?php declare(strict_types=1);

namespace Concept\Extensions\DatabaseEloquent\Console\Commands;

use Concept\Extensions\DatabaseEloquent\Registries\MigrationRegistry;
use Concept\Extensions\DatabaseEloquent\SeederManager;
use Illuminate\Database\Capsule\Manager as CapsuleManager;
use Illuminate\Database\Migrations\Migrator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Drop all tables, then re-run migrations (Laravel-style migrate:fresh).
 * Does not rely on migration down() — safe when FKs block rollback order.
 */
final class DbFreshCommand extends Command
{
    private const string COMMAND_NAME = 'db:fresh';
    private const string COMMAND_DESCRIPTION = 'Drop all tables and re-run all migrations';
    private const string OPTION_SEED = 'seed';
    private const string OPTION_SEED_DESCRIPTION = 'Run database seeders after migrating';
    private const string OPTION_FORCE = 'force';
    private const string OPTION_FORCE_DESCRIPTION = 'Skip the confirmation prompt';

    private const string MSG_STARTING = 'Refreshing database from scratch...';
    private const string MSG_CONFIRM = 'This will DROP ALL TABLES on the default connection. Continue?';
    private const string MSG_ABORTED = 'Aborted.';
    private const string MSG_DROPPING = 'Dropping all tables...';
    private const string MSG_DROPPED = 'All tables dropped.';
    private const string MSG_MIGRATING = 'Running migrations...';
    private const string MSG_MIGRATED = ' <info>✔</info> Migrated: <comment>%s</comment> ... ';
    private const string MSG_NOTHING = 'No migrations found.';
    private const string MSG_SEEDING = 'Running seeders...';
    private const string MSG_SEEDED = ' <info>✔</info> Seeded: <comment>%s</comment> ... ';
    private const string MSG_SUCCESS = 'Database refreshed successfully.';
    private const string ERR_FAILED = 'Database refresh failed: %s';
    private const string ERR_FORCE_REQUIRED = 'db:fresh is destructive. Re-run with --force (e.g. composer console -- db:fresh --force).';

    public function __construct(
        private readonly CapsuleManager $capsule,
        private readonly Migrator $migrator,
        private readonly MigrationRegistry $migrationRegistry,
        private readonly SeederManager $seeder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription(self::COMMAND_DESCRIPTION)
            ->addOption(
                self::OPTION_SEED,
                null,
                InputOption::VALUE_NONE,
                self::OPTION_SEED_DESCRIPTION,
            )
            ->addOption(
                self::OPTION_FORCE,
                'f',
                InputOption::VALUE_NONE,
                self::OPTION_FORCE_DESCRIPTION,
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title(self::MSG_STARTING);

        $force = (bool) $input->getOption(self::OPTION_FORCE);
        if (!$force) {
            if (!$input->isInteractive()) {
                $io->error(self::ERR_FORCE_REQUIRED);

                return Command::FAILURE;
            }
            if (!$io->confirm(self::MSG_CONFIRM, false)) {
                $io->warning(self::MSG_ABORTED);

                return Command::SUCCESS;
            }
        }

        try {
            $io->section(self::MSG_DROPPING);
            $this->capsule->schema()->dropAllTables();
            $io->writeln(self::MSG_DROPPED);

            $io->section(self::MSG_MIGRATING);
            if (!$this->migrator->repositoryExists()) {
                $this->migrator->getRepository()->createRepository();
            }

            /** @var list<string> $paths */
            $paths = $this->migrationRegistry->all();
            $executed = $this->migrator->run($paths);
            if ($executed === []) {
                $io->info(self::MSG_NOTHING);
            } else {
                foreach ($executed as $migration) {
                    $io->writeln(sprintf(self::MSG_MIGRATED, $migration));
                }
            }

            if ((bool) $input->getOption(self::OPTION_SEED)) {
                $io->section(self::MSG_SEEDING);
                foreach ($this->seeder->run() as $seederClass) {
                    $io->writeln(sprintf(self::MSG_SEEDED, $seederClass));
                }
            }

            $io->newLine();
            $io->success(self::MSG_SUCCESS);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error(sprintf(self::ERR_FAILED, $exception->getMessage()));

            return Command::FAILURE;
        }
    }
}
