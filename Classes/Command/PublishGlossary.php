<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;

final class PublishGlossary extends Command
{
    private ManagedGlossaryService $glossaries;

    public function __construct(ManagedGlossaryService $glossaries)
    {
        parent::__construct();
        $this->glossaries = $glossaries;
    }

    protected function configure(): void
    {
        $this->addOption('glossary', null, InputOption::VALUE_REQUIRED, 'UID of the AutoTranslate glossary');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate and calculate the effective terminology without publishing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $id = (int)$input->getOption('glossary');
        if ($id < 1) {
            $io->error('Specify a glossary record ID with --glossary.');
            return self::INVALID;
        }
        try {
            $result = $this->glossaries->publish($id, (bool)$input->getOption('dry-run'));
        } catch (\Exception $error) {
            $io->error($error->getMessage());
            return self::FAILURE;
        }
        $io->success(sprintf('%d terms, %d affected page contexts, %d terminology combinations.',
            $result['entries'], $result['scopes'], $result['combinations']));
        return self::SUCCESS;
    }
}
