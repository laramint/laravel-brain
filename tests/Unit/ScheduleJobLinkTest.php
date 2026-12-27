<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use LaraMint\LaravelBrain\Analysis\AnalysisResult;
use LaraMint\LaravelBrain\Analysis\ProjectAnalyzer;
use LaraMint\LaravelBrain\Graph\Graph;

const PRUNE_JOB = 'app_jobs_pruneexports::handle';

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/brain-schedule-job-'.uniqid();

    $container = new Container;
    Container::setInstance($container);
    $container->instance('config', new Repository(['app' => ['name' => 'ScheduleJobLink']]));
});

afterEach(function () {
    Container::setInstance(null);
    exec('rm -rf '.escapeshellarg($this->root));
});

/**
 * @param  string  $path  the file that holds the schedule
 * @param  string  $code  its code after the opening tag
 */
function scanScheduledJob(string $root, string $path, string $code): AnalysisResult
{
    $files = [
        $path => $code,
        'app/Jobs/PruneExports.php' => 'namespace App\Jobs; class PruneExports { public $tries = 3; public function __construct(private int $days = 7) {} public function handle() {} }',
    ];

    foreach ($files as $file => $source) {
        if (! is_dir(dirname("{$root}/{$file}"))) {
            mkdir(dirname("{$root}/{$file}"), 0o777, true);
        }
        file_put_contents("{$root}/{$file}", "<?php\n".$source);
    }

    return (new ProjectAnalyzer)->analyze($root, function () {});
}

/** @return list<string> the edges that leave a schedule node, as "schedule label -label-> target (type)" */
function scheduleEdges(Graph $graph): array
{
    $edges = [];
    foreach ($graph->edges() as $edge) {
        $source = $graph->getNode($edge->source);
        if ($source?->type === 'schedule') {
            $edges[] = "{$source->label} -{$edge->label}-> {$edge->target} ({$edge->type})";
        }
    }

    return $edges;
}

it('links a scheduled job to the job it runs', function (string $path, string $code) {
    $graph = scanScheduledJob($this->root, $path, $code)->fullGraph;

    expect(scheduleEdges($graph))->toBe(['App\Jobs\PruneExports (daily) -runs-> '.PRUNE_JOB.' (schedule-to-job)'])
        ->and($graph->getNode(PRUNE_JOB)?->type)->toBe('job')
        ->and($graph->getNode(PRUNE_JOB)?->data['file'])->toEndWith('app/Jobs/PruneExports.php');
})->with([
    'facade, instance' => ['routes/console.php', 'use App\Jobs\PruneExports; use Illuminate\Support\Facades\Schedule; Schedule::job(new PruneExports(30), "low")->daily();'],
    'facade, class name' => ['routes/console.php', 'use App\Jobs\PruneExports; use Illuminate\Support\Facades\Schedule; Schedule::job(PruneExports::class)->daily();'],
    'facade, aliased import' => ['routes/console.php', 'use App\Jobs\PruneExports as Prune; use Illuminate\Support\Facades\Schedule; Schedule::job(new Prune)->daily();'],
    'facade, string' => ['routes/console.php', 'use Illuminate\Support\Facades\Schedule; Schedule::job("App\\\\Jobs\\\\PruneExports")->daily();'],
    'kernel' => ['app/Console/Kernel.php', 'namespace App\Console; use App\Jobs\PruneExports; use Illuminate\Console\Scheduling\Schedule; class Kernel { protected function schedule(Schedule $schedule) { $schedule->job(new PruneExports)->daily(); } }'],
    'kernel, grouped import' => ['app/Console/Kernel.php', 'namespace App\Console; use App\Jobs\{PruneExports}; use Illuminate\Console\Scheduling\Schedule; class Kernel { protected function schedule(Schedule $schedule) { $schedule->job(new PruneExports)->daily(); } }'],
    'kernel, class name from an imported namespace' => ['app/Console/Kernel.php', 'namespace App\Console; use App\Jobs; use Illuminate\Console\Scheduling\Schedule; class Kernel { protected function schedule(Schedule $schedule) { $schedule->job(Jobs\PruneExports::class)->daily(); } }'],
    'withSchedule()' => ['bootstrap/app.php', 'use App\Jobs\PruneExports; use Illuminate\Console\Scheduling\Schedule; return $app->withSchedule(function (Schedule $schedule) { $schedule->job(new PruneExports)->daily(); });'],
]);

it('shows the job on the tab of the schedule', function () {
    $result = scanScheduledJob($this->root, 'routes/console.php', 'use App\Jobs\PruneExports; use Illuminate\Support\Facades\Schedule; Schedule::job(new PruneExports)->daily();');

    $tabs = array_filter($result->subgraphs, static fn (Graph $graph): bool => $graph->hasNode(PRUNE_JOB));

    expect($tabs)->toHaveCount(1)
        ->and(scheduleEdges(array_values($tabs)[0]))->toHaveCount(1);
});

it('leads two schedules of one job to the same node', function () {
    $graph = scanScheduledJob($this->root, 'routes/console.php', 'use App\Jobs\PruneExports; use Illuminate\Support\Facades\Schedule; Schedule::job(new PruneExports)->daily(); Schedule::job(new PruneExports(1))->hourly();')->fullGraph;

    expect(scheduleEdges($graph))->toBe([
        'App\Jobs\PruneExports (daily) -runs-> '.PRUNE_JOB.' (schedule-to-job)',
        'App\Jobs\PruneExports (hourly) -runs-> '.PRUNE_JOB.' (schedule-to-job)',
    ]);
});

it('lists a scheduled job whose class it cannot find, without a node for the class', function () {
    $graph = scanScheduledJob($this->root, 'routes/console.php', 'use Illuminate\Support\Facades\Schedule; Schedule::job(new \Vendor\Package\SyncJob)->daily();')->fullGraph;

    $labels = array_map(static fn ($node): string => "{$node->type}: {$node->label}", $graph->nodes());

    expect(array_values($labels))->toBe(['schedule: Vendor\Package\SyncJob (daily)']);
});

it('leaves out a scheduled job that is a variable', function () {
    $graph = scanScheduledJob($this->root, 'routes/console.php', 'use Illuminate\Support\Facades\Schedule; Schedule::job($job)->daily();')->fullGraph;

    expect($graph->nodes())->toBe([]);
});
