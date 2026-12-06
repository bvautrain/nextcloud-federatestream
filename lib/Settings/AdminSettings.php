<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Settings;

use OCA\FederatedStream\Config\ConfigService;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\AppFramework\Http\TemplateResponse;

final class AdminSettings implements ISettings {
    public function __construct(
        private ConfigService $config,
        private IURLGenerator $urlGenerator,
    ) {
    }

    public function getForm(): TemplateResponse {
        return new TemplateResponse('federatedstream', 'admin', [
            'settings' => $this->config->getSettings(),
            'saveUrl' => $this->urlGenerator->linkToRoute('federatedstream.settings.save'),
            'resetUrl' => $this->urlGenerator->linkToRoute('federatedstream.settings.reset'),
        ]);
    }

    public function getSection(): string {
        return 'server';
    }

    public function getPriority(): int {
        return 80;
    }
}
