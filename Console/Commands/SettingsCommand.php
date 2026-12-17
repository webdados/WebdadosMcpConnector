<?php

namespace Modules\WebdadosMcpConnector\Console\Commands;

use Illuminate\Console\Command;
use Modules\WebdadosMcpConnector\Support\Settings;

class SettingsCommand extends Command
{
    protected $signature = 'webdadosmcpconnector:settings {key? : enabled, writes_enabled (changes), sending_enabled or allowed_origins} {value? : on/off, or the origins separated by spaces}';

    protected $description = 'Show or change the connector\'s admin settings.';

    public function handle()
    {
        $key = $this->argument('key');
        if ($key === null) {
            foreach (array_keys(Settings::DEFAULTS) as $name) {
                $value = Settings::get($name);
                $this->line(str_pad($name, 18).(is_bool(Settings::DEFAULTS[$name]) ? ($value ? 'on' : 'off') : str_replace("\n", ' ', (string) $value)));
            }

            return 0;
        }
        if (!array_key_exists($key, Settings::DEFAULTS)) {
            $this->error('Unknown setting. Known: '.implode(', ', array_keys(Settings::DEFAULTS)));

            return 1;
        }
        $value = $this->argument('value');
        if ($value === null) {
            $this->error('Give a value.');

            return 1;
        }
        if (is_bool(Settings::DEFAULTS[$key])) {
            if (!in_array(strtolower($value), ['on', 'off', '1', '0', 'true', 'false'], true)) {
                $this->error('Use on or off.');

                return 1;
            }
            $value = in_array(strtolower($value), ['on', '1', 'true'], true);
        } else {
            $value = implode("\n", preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY));
        }
        Settings::set($key, $value);
        $this->info($key.' set.');

        return 0;
    }
}
