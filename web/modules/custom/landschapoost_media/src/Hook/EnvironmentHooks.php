<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Component\Utility\Html;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Site\Settings;

/**
 * Which copy of the site is this? A coloured label at the top of the
 * Navigation sidebar: DEV (Mac), STAGING (Chromebook), PROD (VPS).
 *
 * Decided 26 December 2026, instead of a coloured site name and Olivero
 * colour (which visitors would see on production) and instead of the
 * Environment Indicator module (4.0.25 doesn't support Navigation yet).
 *
 * Name and colour come from each machine's own settings.local.php, which is
 * not in git, so every machine keeps its own label:
 *
 *   $settings['landschapoost_environment'] = ['label' => 'DEV', 'color' => '#1b6ac9'];
 *
 * Only logged-in users who have the Navigation sidebar see it; visitors never.
 * No setting → no label.
 */
final class EnvironmentHooks
{
    // #region navigationContentTop() — the label in the Navigation sidebar
    #[Hook('navigation_content_top')]
    public function navigationContentTop(): array
    {
        $environment = Settings::get('landschapoost_environment');
        if (!is_array($environment) || empty($environment['label'])) {
            return [];
        }

        // Only a real colour code (#abc or #aabbcc) goes into the style attribute.
        $color = (string) ($environment['color'] ?? '');
        if (!preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $color)) {
            $color = '#555555';
        }

        return [
            'landschapoost_environment' => [
                '#type' => 'html_tag',
                '#tag' => 'div',
                '#value' => Html::escape((string) $environment['label']),
                '#attributes' => [
                    'class' => ['lo-environment'],
                    'style' => '--lo-environment-color: ' . $color,
                    'title' => 'Landschap Oost — ' . Html::escape((string) $environment['label']),
                ],
                '#attached' => ['library' => ['landschapoost_media/environment']],
            ],
        ];
    }
    // #endregion
}
