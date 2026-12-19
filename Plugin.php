<?php
namespace Kanboard\Plugin\Sprout;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Sprout\Api\Procedure;
use Kanboard\Plugin\Sprout\Model\Garden;
use Kanboard\Plugin\Sprout\Model\Handoffs;
use Kanboard\Plugin\Sprout\Model\McpTools;

final class Plugin extends Base
{
    public function initialize()
    {
        $this->container['sproutGarden'] = static fn ($c) => new Garden($c);
        $this->container['sproutHandoffs'] = static fn ($c) => new Handoffs($c);
        if (isset($this->container['api'])) {
            // Named callbacks, not withObject(): the handler would otherwise reach any public method of the object by name.
            $procedure = new Procedure($this->container);
            $handler = $this->api->getProcedureHandler();
            foreach (Procedure::METHODS as $method) {
                $handler->withCallback($method, \Closure::fromCallable([$procedure, $method]));
            }
        }
        if (!isset($this->container['hook'])) {
            return;
        }
        $this->hook->on('template:header:dropdown', ['template' => 'Sprout:link']);
        $this->hook->on('template:project-header:view-switcher', ['template' => 'Sprout:tab']);
        $this->hook->on('kit:apps', fn () => [[
            'id' => 'sprout.garden', 'label' => t('Sprout'), 'icon' => 'leaf',
            'keywords' => ['plants', 'garden', 'water', 'watering', 'care', 'houseplants'],
            'route' => ['SproutController', 'index', 'plugin' => 'Sprout'],
            'can' => fn (array $user): bool => $this->helper->user->hasAccess('SproutController', 'index'),
        ]]);
        $this->hook->on('switchboard:search', fn (array $ctx) => [[
            'id' => 'sprout.plants', 'title' => t('Sprout'), 'prefix' => '',
            'permission' => Role::APP_USER, 'order' => static fn (array $ctx) => 40,
            'external' => false,
            'search' => fn (array $user, string $term, ?string $cursor, int $limit) =>
                $this->sproutGarden->search($term, $cursor, $limit),
        ]]);
    }

    public function onStartup()
    {
        if (strcasecmp((string)$this->router->getPlugin(), 'Sprout') === 0) {
            foreach (['css', 'js'] as $type) {
                $this->hook->on('template:layout:'.$type, ['template' => 'plugins/Sprout/Assets/sprout.'.$type]);
            }
        }
    }

    /** Local handlers behind mcp-tools.json, called by McpServer when it is installed. */
    public function getMcpHandlers(): array
    {
        return (new McpTools($this->container))->handlers();
    }

    public function getPluginName() { return 'Sprout'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Share plant care in a project: see what needs water, log it in one tap and hand the plants off for a trip.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-sprout'; }
    public function getPluginLicense() { return 'MIT'; }
}
