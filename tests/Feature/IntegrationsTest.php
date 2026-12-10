<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Isaidgitmenow\LaravelErrors\Attributes\ErrorCode;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\LogAs;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;
use Isaidgitmenow\LaravelErrors\ErrorsServiceProvider;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Integrations\Sentry\AttributesEventProcessor;
use Livewire\Component;
use Livewire\Livewire;
use RuntimeException;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Severity;
use Sentry\State\HubInterface;
use Sentry\State\Scope;

// ---------------------------------------------------------------- fixtures

#[HttpCode(402)]
#[ErrorCode('CARD_DECLINED')]
#[WithContext(['userId', 'password'])]
class CardDeclined extends RuntimeException
{
    public int $userId = 42;
    public string $password = 'hunter2';
}

#[LogAs('critical')]
class CriticalFailure extends RuntimeException {}

class ContextMethodFails extends RuntimeException
{
    /** @return array<string, mixed> */
    #[WithContext]
    public function boom(): array
    {
        throw new \LogicException('context method failed');
    }
}

class ActionComponent extends Component
{
    public string $name = 'kept';

    public function pay(): void
    {
        throw new CardDeclined('Your card was declined.');
    }

    public function validateSomething(): void
    {
        throw ValidationException::withMessages(['name' => 'Name is invalid.']);
    }

    public function render(): string
    {
        return '<div>{{ $name }}</div>';
    }
}

class MountFailsComponent extends Component
{
    public function mount(): void
    {
        throw new CardDeclined('mount failed');
    }

    public function render(): string
    {
        return '<div></div>';
    }
}

// ---------------------------------------------------------------- Livewire hook

describe('Livewire ExceptionHook (livewire_mode = hook)', function () {
    beforeEach(function () {
        $this->app->register(\Livewire\LivewireServiceProvider::class);
        \Filament\Facades\Filament::$panel = null;
        \Filament\Notifications\Notification::flush();
        ExceptionInspector::flushCache();
    });

    it('stops an action exception and dispatches laravel-errors:error with the public data', function () {
        Livewire::test(ActionComponent::class)
            ->call('pay')
            ->assertSet('name', 'kept')
            ->assertDispatched('laravel-errors:error', function (string $event, array $params) {
                return $params['status'] === 402
                    && $params['message'] === 'Your card was declined.'
                    && $params['code'] === 'CARD_DECLINED'
                    && is_string($params['errorId']) && $params['errorId'] !== '';
            });

    });

    it('reports the exception itself, since stopping propagation keeps it away from Laravel\'s handler', function () {
        // Called directly: Livewire::test() swaps in a handler whose report() does nothing.
        $reported = [];
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e->getMessage();
        });
        $hook = new \Isaidgitmenow\LaravelErrors\Integrations\Livewire\ExceptionHook();
        $hook->setComponent(new ActionComponent());
        $stopped = false;

        $afterAction = $hook->call('pay', [], fn () => null);
        $hook->exception(new CardDeclined('Your card was declined.'), function () use (&$stopped) {
            $stopped = true;
        });
        $afterAction();

        expect($reported)->toBe(['Your card was declined.'])
            ->and($stopped)->toBeTrue();
    });

    it('does not stop or report an exception that happens outside an action', function () {
        $reported = [];
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e->getMessage();
        });
        $hook = new \Isaidgitmenow\LaravelErrors\Integrations\Livewire\ExceptionHook();
        $hook->setComponent(new ActionComponent());
        $stopped = false;

        $hook->exception(new CardDeclined('render failed'), function () use (&$stopped) {
            $stopped = true;
        });

        expect($reported)->toBe([])->and($stopped)->toBeFalse();
    });

    it('also sends a Filament notification when the component runs on a panel page', function (string $page) {
        \Filament\Facades\Filament::$panel = 'admin';
        $this->app->instance('request', \Illuminate\Http\Request::create($page));
        $hook = new \Isaidgitmenow\LaravelErrors\Integrations\Livewire\ExceptionHook();
        $hook->setComponent(new ActionComponent());

        $afterAction = $hook->call('pay', [], fn () => null);
        $hook->exception(new CardDeclined('Your card was declined.'), fn () => null);
        $afterAction();

        expect(\Filament\Notifications\Notification::$lastNotification)
            ->toMatchArray(['title' => 'Your card was declined.', 'danger' => true]);
    })->with(['/admin', '/admin/orders/5']);

    it('still stops the exception and dispatches the event when the Filament notification fails', function () {
        \Filament\Facades\Filament::$panel = 'admin';
        \Filament\Notifications\Notification::$failSend = true;
        Log::spy();
        $this->app->instance('request', \Illuminate\Http\Request::create('/admin/orders'));
        $hook = new \Isaidgitmenow\LaravelErrors\Integrations\Livewire\ExceptionHook();
        $hook->setComponent(new ActionComponent());
        $stopped = false;

        $afterAction = $hook->call('pay', [], fn () => null);
        $hook->exception(new CardDeclined('Your card was declined.'), function () use (&$stopped) {
            $stopped = true;
        });
        $afterAction();

        expect($stopped)->toBeTrue();
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'Filament notification failed'));
    });

    it('sends no Filament notification outside the panel, although Filament 3 always has a current panel', function (string $page) {
        \Filament\Facades\Filament::$panel = 'admin';   // the default panel is "current" on every request in Filament 3
        $this->app->instance('request', \Illuminate\Http\Request::create($page));
        $hook = new \Isaidgitmenow\LaravelErrors\Integrations\Livewire\ExceptionHook();
        $hook->setComponent(new ActionComponent());

        $afterAction = $hook->call('pay', [], fn () => null);
        $hook->exception(new CardDeclined('Your card was declined.'), fn () => null);
        $afterAction();

        expect(\Filament\Notifications\Notification::$lastNotification)->toBe([]);   // flushed in beforeEach
    })->with(['/shop/checkout', '/administrator']);

    it('lets pass-through exceptions (validation) reach Livewire\'s native handling', function () {
        Livewire::test(ActionComponent::class)
            ->call('validateSomething')
            ->assertHasErrors(['name'])
            ->assertNotDispatched('laravel-errors:error');
    });

    it('lets exceptions outside actions (mount) propagate to Laravel\'s handler', function () {
        try {
            Livewire::test(MountFailsComponent::class);
            $thrown = null;
        } catch (\Throwable $thrown) {
        }

        // Blade may wrap it in a ViewException; the package's origin() unwraps the chain.
        expect($thrown)->not->toBeNull()
            ->and(ExceptionInspector::origin($thrown))->toBeInstanceOf(CardDeclined::class);
    });

    it('steps aside in debug mode so the developer sees Ignition', function () {
        config()->set('app.debug', true);

        expect(fn () => Livewire::test(ActionComponent::class)->call('pay'))->toThrow(CardDeclined::class);
    });

    it('is inactive when livewire_mode is json', function () {
        config()->set('errors.livewire_mode', 'json');

        expect(fn () => Livewire::test(ActionComponent::class)->call('pay'))->toThrow(CardDeclined::class);
    });
});

// ---------------------------------------------------------------- Sentry event processor

describe('Sentry AttributesEventProcessor', function () {
    beforeEach(function () {
        config()->set('errors.sanitize', ['password']);
        ExceptionInspector::flushCache();
    });

    it('tags, fingerprints and adds the sanitized context to the event', function () {
        $e     = new CardDeclined('declined');
        $event = (new AttributesEventProcessor())(Event::createEvent(), EventHint::fromArray(['exception' => $e]));

        expect($event->getTags())->toMatchArray([
                'error_id'        => \Isaidgitmenow\LaravelErrors\Support\ErrorIdentity::for($e),
                'exception_class' => CardDeclined::class,
                'error_code'      => 'CARD_DECLINED',
            ])
            ->and($event->getFingerprint())->toBe(['CARD_DECLINED'])
            ->and($event->getContexts()['error'])->toBe(['userId' => 42, 'password' => '[REDACTED]'])
            ->and((string) $event->getLevel())->toBe((string) Severity::warning());
    });

    it('maps #[LogAs] levels to Sentry severities', function () {
        $event = (new AttributesEventProcessor())(Event::createEvent(), EventHint::fromArray(['exception' => new CriticalFailure()]));

        expect((string) $event->getLevel())->toBe((string) Severity::fatal());
    });

    it('does not override the level when the level-bearing cause is wrapped by a new exception', function () {
        $e     = new \LogicException('ledger out of sync', 0, new CriticalFailure());
        $event = (new AttributesEventProcessor())(Event::createEvent(), EventHint::fromArray(['exception' => $e]));

        expect($event->getLevel())->toBeNull();
    });

    it('does not override the level of exceptions without level attributes', function () {
        $event = (new AttributesEventProcessor())(Event::createEvent(), EventHint::fromArray(['exception' => new RuntimeException()]));

        expect($event->getLevel())->toBeNull()
            ->and($event->getTags())->toHaveKey('error_id')
            ->and($event->getTags())->not->toHaveKey('error_code');
    });

    it('leaves events without an exception untouched', function () {
        $original = Event::createEvent();

        expect((new AttributesEventProcessor())($original, null)->getTags())->toBe([]);
    });

    it('still decorates the event and logs once when a #[WithContext] method fails', function () {
        Log::spy();

        $event = (new AttributesEventProcessor())(Event::createEvent(), EventHint::fromArray(['exception' => new ContextMethodFails()]));

        expect($event)->toBeInstanceOf(Event::class);
        Log::shouldHaveReceived('critical')->once()
            ->withArgs(fn (string $message) => str_contains($message, '#[WithContext] method failed'));
    });

    it('is registered as a global event processor when the Sentry hub is bound', function () {
        $this->app->instance(HubInterface::class, \Sentry\SentrySdk::getCurrentHub());
        (new ErrorsServiceProvider($this->app))->packageBooted();

        $e     = new CardDeclined('declined');
        $event = (new Scope())->applyToEvent(Event::createEvent(), EventHint::fromArray(['exception' => $e]));

        expect($event?->getTags())->toHaveKey('error_code', 'CARD_DECLINED');
    });
});
