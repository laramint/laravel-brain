<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use LaraMint\LaravelBrain\Analysis\CallChainEdge;
use LaraMint\LaravelBrain\Analysis\MethodTracer;
use LaraMint\LaravelBrain\Analysis\ProjectAnalyzer;

const STATIC_CALLER = 'App\\Services\\Invoicing';

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/brain-static-'.uniqid();

    $container = new Container;
    Container::setInstance($container);
    $container->instance('config', new Repository(['app' => ['name' => 'StaticCalls']]));
});

afterEach(function () {
    Container::setInstance(null);
    exec('rm -rf '.escapeshellarg($this->root));
});

/**
 * @param  array<string, string>  $files  path in the project => code after the opening tag
 */
function writeStaticCallProject(string $root, array $files): void
{
    foreach ($files as $path => $code) {
        if (! is_dir(dirname("{$root}/{$path}"))) {
            mkdir(dirname("{$root}/{$path}"), 0o777, true);
        }
        file_put_contents("{$root}/{$path}", "<?php\n".$code);
    }
}

/**
 * The hops of `Invoicing::run()`, whose body is `$body`, as "Fqcn::method (type)".
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function staticCallHops(string $root, string $body, array $files = [], string $uses = '', string $extends = ''): array
{
    writeStaticCallProject($root, [
        'app/Services/Invoicing.php' => "namespace App\\Services; {$uses} class Invoicing {$extends} { public function run() { {$body} } public static function helper() {} }",
        ...$files,
    ]);

    return array_map(
        static fn (CallChainEdge $edge): string => "{$edge->callerFqcn}::{$edge->callerMethod} -> {$edge->calleeFqcn}::{$edge->calleeMethod} ({$edge->type})",
        (new MethodTracer)->traceMethod(STATIC_CALLER, 'run', ['App\\' => [$root.'/app']], $root),
    );
}

it('traces a static call on a service, and what the called method does', function () {
    $hops = staticCallHops($this->root, 'return InvoiceNumber::next();', [
        'app/Services/InvoiceNumber.php' => 'namespace App\Services; class InvoiceNumber { public static function next() { return Sequence::increment(); } }',
        'app/Services/Sequence.php' => 'namespace App\Services; class Sequence { public static function increment() {} }',
    ]);

    expect($hops)->toBe([
        'App\Services\Invoicing::run -> App\Services\InvoiceNumber::next (service)',
        'App\Services\InvoiceNumber::next -> App\Services\Sequence::increment (service)',
    ]);
});

it('traces a static call on the class itself', function (string $receiver) {
    expect(staticCallHops($this->root, "{$receiver}::helper();"))
        ->toBe(['App\Services\Invoicing::run -> App\Services\Invoicing::helper (service)']);
})->with(['self', 'static']);

it('traces a parent call when the project declares the parent', function () {
    $hops = staticCallHops($this->root, 'parent::run();', [
        'app/Services/Billing.php' => 'namespace App\Services; class Billing { public function run() {} }',
    ], extends: 'extends Billing');

    expect($hops)->toBe(['App\Services\Invoicing::run -> App\Services\Billing::run (service)']);
});

it('reads an event dispatched on its own class as a dispatch of the event', function (string $verb) {
    // The same hop `event(new InvoicePaid)` gives, so both reach the listeners.
    $hops = staticCallHops($this->root, "\\App\\Events\\InvoicePaid::{$verb}();", [
        'app/Events/InvoicePaid.php' => 'namespace App\Events; class InvoicePaid { use \Illuminate\Foundation\Events\Dispatchable; }',
    ]);

    expect($hops)->toBe(['App\Services\Invoicing::run -> App\Events\InvoicePaid::__construct (event)']);
})->with(['dispatch', 'dispatchIf', 'dispatchUnless', 'broadcast']);

it('reads every dispatch verb of a job as a run of its handle()', function (string $verb) {
    // No job declares these: they come from a trait of the framework. A hop to
    // `SendInvoice::dispatchSync` would name a method that does not run any of the job's code.
    $hops = staticCallHops($this->root, "\\App\\Jobs\\SendInvoice::{$verb}();", [
        'app/Jobs/SendInvoice.php' => 'namespace App\Jobs; class SendInvoice { use \Illuminate\Foundation\Bus\Dispatchable; public function handle() {} }',
    ]);

    expect($hops)->toBe(['App\Services\Invoicing::run -> App\Jobs\SendInvoice::handle (job)']);
})->with(['dispatch', 'dispatchIf', 'dispatchUnless', 'dispatchSync', 'dispatchAfterResponse']);

it('traces a static method that a job declares itself', function () {
    $hops = staticCallHops($this->root, '\App\Jobs\SendInvoice::queueName();', [
        'app/Jobs/SendInvoice.php' => 'namespace App\Jobs; class SendInvoice { public static function queueName() {} }',
    ]);

    expect($hops)->toBe(['App\Services\Invoicing::run -> App\Jobs\SendInvoice::queueName (job)']);
});

it('traces a static call on an enum', function () {
    $hops = staticCallHops($this->root, 'InvoiceState::from("paid");', [
        'app/Services/InvoiceState.php' => 'namespace App\Services; enum InvoiceState: string { case Paid = "paid"; }',
    ]);

    expect($hops)->toBe(['App\Services\Invoicing::run -> App\Services\InvoiceState::from (enum)']);
});

it('leaves out a static call on a class the project does not declare', function () {
    // The project has a Carbon class of its own. The file lookup falls back to the short name, so
    // the namespace in the file is what tells the two apart.
    $hops = staticCallHops($this->root, 'Carbon::now(); \Vendor\Package\Client::make(); Cache::get("key");', [
        'app/Support/Carbon.php' => 'namespace App\Support; class Carbon { public static function now() {} }',
    ], uses: 'use Carbon\Carbon; use Illuminate\Support\Facades\Cache;');

    expect($hops)->toBe([]);
});

it('leaves out a static method of a model that is not a query', function () {
    // A `model` hop reads as a query, and this call runs none.
    $hops = staticCallHops($this->root, '\App\Models\Invoice::find(1); \App\Models\Invoice::draft();', [
        'app/Models/Invoice.php' => 'namespace App\Models; class Invoice extends \Illuminate\Database\Eloquent\Model { public static function draft() {} }',
    ]);

    expect($hops)->toBe(['App\Services\Invoicing::run -> App\Models\Invoice::find (model)']);
});

it('leads a route through a facade call to the class behind it', function () {
    writeStaticCallProject($this->root, [
        'routes/web.php' => 'use App\Http\Controllers\InvoiceController; use Illuminate\Support\Facades\Route; Route::get("/invoices", [InvoiceController::class, "index"]);',
        'app/Http/Controllers/InvoiceController.php' => 'namespace App\Http\Controllers; use App\Facades\Ledger; class InvoiceController { public function index() { return Ledger::total(); } }',
        'app/Facades/Ledger.php' => 'namespace App\Facades; use Illuminate\Support\Facades\Facade; class Ledger extends Facade { protected static function getFacadeAccessor() { return \App\Services\LedgerBook::class; } }',
        'app/Services/LedgerBook.php' => 'namespace App\Services; class LedgerBook { public function total() {} }',
    ]);

    $edges = [];
    foreach ((new ProjectAnalyzer)->analyze($this->root, function () {})->fullGraph->edges() as $edge) {
        $edges[$edge->type] = [$edge->source, $edge->target];
    }

    expect($edges['action-to-facade'] ?? null)
        ->toBe(['action::App\Http\Controllers\InvoiceController::index', 'app_facades_ledger::total'])
        ->and($edges['facade-resolves-to'] ?? null)
        ->toBe(['app_facades_ledger::total', 'app_services_ledgerbook::total']);
});
