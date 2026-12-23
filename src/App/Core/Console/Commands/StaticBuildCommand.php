<?php

namespace Albert\App\Core\Console\Commands;

use Albert\App\Core\Http\Router;
use Albert\App\Core\View\StaticSiteBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'static:build',
    description: 'Render Twig pages (App/resources/views/pages) to plain HTML in public/'
)]
class StaticBuildCommand extends Command
{
    public function __construct(private readonly StaticSiteBuilder $builder, private readonly Router $router)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'force',
            'f',
            InputOption::VALUE_NONE,
            'Overwrite files in public/ that static:build did not generate'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->builder->build((bool) $input->getOption('force'));

        if ($result['pages'] === [] && $result['removed'] === []) {
            $output->writeln('<comment>No pages found in App/resources/views/pages/.</comment>');

            return Command::SUCCESS;
        }

        $failed = false;
        $rows = [];
        foreach ($result['pages'] as $page) {
            $status = match ($page['status']) {
                'written' => '<info>written</info>',
                'unchanged' => 'unchanged',
                default => "<error>{$page['status']}</error>",
            };
            $failed = $failed || in_array($page['status'], ['error', 'conflict'], true);
            $rows[] = [$page['url'], $page['template'], 'public/' . $page['output'], $status];
        }
        foreach ($result['removed'] as $removed) {
            $rows[] = ['', '(template deleted)', 'public/' . $removed, '<comment>removed</comment>'];
        }

        (new Table($output))->setHeaders(['URL', 'Template', 'Output', 'Status'])->setRows($rows)->render();

        foreach ($result['pages'] as $page) {
            if (isset($page['error'])) {
                $output->writeln("<error>{$page['template']}: {$page['error']}</error>");
            }
            // "/docs/" is also reachable as "/docs": check both spellings.
            $paths = array_unique([$page['url'], rtrim($page['url'], '/') ?: '/']);
            foreach ($this->router->all() as $route) {
                $hit = array_filter($paths, fn (string $path) => $route->matches($path) !== null);
                if (in_array($route->method(), ['GET', 'HEAD'], true) && $hit !== []) {
                    $output->writeln(sprintf(
                        '<comment>Warning: %s shadows route GET %s — the web server serves the HTML,'
                            . ' so the route never runs there. Remove one of them.</comment>',
                        $page['url'],
                        $route->uri()
                    ));
                }
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
