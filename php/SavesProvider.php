<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class SavesProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-saves::settings.$key");
        $rights = ['view', 'switch', 'change', 'delete', 'download', 'plan'];
        $this->registerPermissions($say('rights'), array_combine($rights, array_map(fn (string $right): string => $say("right_$right"), $rights)));
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), Rules::form()));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // After every other extension has started, so that ours stands in front.
        $this->app->booted(function (): void {
            foreach (Closed::ACTIONS as $action) {
                $this->wrapAction($action, fn (object $inner): object => Closed::around($action, $inner));
            }
        });
        Event::listen(RouteMatched::class, Closed::download(...));
        $this->registerCommands([ForgetCommand::class]);
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->call(Clock::tick(...))->everyMinute()->name('saves:clock')->withoutOverlapping(5);
            $schedule->call(Cleaner::run(...))->hourly()->name('saves:clean')->withoutOverlapping(30);
        });
    }
}
