<?php

namespace justinholtweb\redpen\widgets;

use Craft;
use craft\base\Widget;
use justinholtweb\redpen\Plugin;

/**
 * Content health at a glance: the latest audit's score, its breakdown, and how the score has moved.
 */
class HealthWidget extends Widget
{
    /**
     * @var int|null Site to report on. Null uses the most recent audit of any site.
     */
    public ?int $siteId = null;

    /**
     * @var int How many past audits to plot.
     */
    public int $trendLength = 10;

    public static function displayName(): string
    {
        return Craft::t('redpen', 'Content health');
    }

    public static function icon(): ?string
    {
        return Craft::getAlias('@justinholtweb/redpen/icon-mask.svg') ?: null;
    }

    public static function isSelectable(): bool
    {
        // The widget reports on audits, which are a Pro feature — offering it on Lite would only ever
        // render an explanation of why it is empty.
        return Plugin::getInstance()->isPro()
            && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_AUDIT);
    }

    public function getTitle(): ?string
    {
        return Craft::t('redpen', 'Content health');
    }

    public function getSettingsHtml(): ?string
    {
        $siteOptions = [['label' => Craft::t('redpen', 'Most recent audit'), 'value' => '']];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteOptions[] = ['label' => $site->name, 'value' => (string)$site->id];
        }

        return Craft::$app->getView()->renderTemplate('redpen/widgets/health-settings', [
            'widget' => $this,
            'siteOptions' => $siteOptions,
        ]);
    }

    public function getBodyHtml(): ?string
    {
        $audits = Plugin::getInstance()->audits;
        $latest = $audits->latestCompleted($this->siteId);

        if ($latest === null) {
            return Craft::$app->getView()->renderTemplate('redpen/widgets/health-empty');
        }

        $trend = $audits->scoreTrend($this->trendLength, $this->siteId);

        return Craft::$app->getView()->renderTemplate('redpen/widgets/health', [
            'audit' => $latest,
            'trend' => $trend,
            'delta' => $this->delta($trend),
            'sparkline' => $this->sparkline($trend),
        ]);
    }

    /**
     * Change in score against the previous audit, or null when there is nothing to compare against.
     *
     * @param array<int, array{date: string, score: float}> $trend
     */
    private function delta(array $trend): ?float
    {
        if (count($trend) < 2) {
            return null;
        }

        $latest = $trend[count($trend) - 1]['score'];
        $previous = $trend[count($trend) - 2]['score'];

        return round($latest - $previous, 2);
    }

    /**
     * An inline SVG polyline of the score trend.
     *
     * Server-rendered rather than a charting library: it is a dozen points, and pulling in Chart.js for
     * that would cost more than the widget is worth — and would need a CDN the CSP may not allow.
     *
     * @param array<int, array{date: string, score: float}> $trend
     */
    private function sparkline(array $trend): ?string
    {
        if (count($trend) < 2) {
            return null;
        }

        $width = 240;
        $height = 44;
        $count = count($trend);

        // Scale to the observed range rather than 0-100, so a site hovering in the 80s still shows
        // movement instead of a flat line near the top.
        $scores = array_column($trend, 'score');
        $min = min($scores);
        $max = max($scores);
        $span = max(1.0, $max - $min);

        $points = [];

        foreach ($trend as $index => $point) {
            // Two points is the minimum, guarded above, so `$count - 1` is never zero here.
            $x = ($index / ($count - 1)) * $width;
            $y = $height - (($point['score'] - $min) / $span) * $height;
            $points[] = round($x, 1) . ',' . round($y, 1);
        }

        return implode(' ', $points);
    }
}
