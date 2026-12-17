<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Vérifie l'intégrité structurelle, fonctionnelle et de sécurité du tableau de bord
 * statique DataLab Watch (`docs/`, PR #127) ainsi que les diagrammes de `Ressources/` (PR #116).
 */
final class ProgressTrackerTest extends TestCase
{
    private string $rootDir;
    private string $docsDir;
    private string $html;
    private string $js;
    private string $css;

    /** @var array<string, mixed> */
    private array $data;

    protected function setUp(): void
    {
        $this->rootDir = dirname(__DIR__, 2);
        $this->docsDir = $this->rootDir . '/docs';

        $html = file_get_contents($this->docsDir . '/index.html');
        $js = file_get_contents($this->docsDir . '/js/app.js');
        $css = file_get_contents($this->docsDir . '/css/style.css');
        $json = file_get_contents($this->docsDir . '/data/progress.json');

        $this->assertIsString($html, 'docs/index.html doit être lisible');
        $this->assertIsString($js, 'docs/js/app.js doit être lisible');
        $this->assertIsString($css, 'docs/css/style.css doit être lisible');
        $this->assertIsString($json, 'docs/data/progress.json doit être lisible');

        $this->html = $html;
        $this->js = $js;
        $this->css = $css;

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->data = $decoded;
    }

    public function testRequiredDocsFilesExistAndAreNonEmpty(): void
    {
        foreach (['README.md', 'index.html', 'css/style.css', 'js/app.js', 'data/progress.json'] as $rel) {
            $path = $this->docsDir . '/' . $rel;
            $this->assertFileExists($path, "Fichier manquant : docs/{$rel}");
            $this->assertGreaterThan(0, filesize($path), "Fichier vide : docs/{$rel}");
        }
    }

    public function testProjectMetadataContractAndHttpsUrls(): void
    {
        $this->assertArrayHasKey('project', $this->data);
        $project = $this->data['project'];
        $this->assertIsArray($project);

        foreach (['name', 'brandAccent', 'tagline', 'question', 'description', 'repo'] as $field) {
            $this->assertIsString($project[$field] ?? null, "project.{$field} doit être une chaîne");
            $this->assertNotSame('', trim($project[$field]), "project.{$field} ne doit pas être vide");
        }

        $this->assertSame('RUIZ-Enrique-25002136/DataLab', $project['repo']);

        foreach (['siteUrl', 'figmaUrl'] as $urlField) {
            if (($project[$urlField] ?? null) !== null && $project[$urlField] !== '') {
                $url = (string) $project[$urlField];
                $this->assertNotFalse(filter_var($url, FILTER_VALIDATE_URL), "URL invalide : project.{$urlField}");
                $this->assertSame('https', parse_url($url, PHP_URL_SCHEME), "project.{$urlField} doit utiliser HTTPS");
            }
        }

        $startedAt = new DateTimeImmutable((string) $project['startedAt']);
        $updatedAt = new DateTimeImmutable((string) $project['updatedAt']);
        $this->assertGreaterThanOrEqual($startedAt->getTimestamp(), $updatedAt->getTimestamp());

        if (($project['targetDate'] ?? null) !== null) {
            $this->assertInstanceOf(DateTimeImmutable::class, new DateTimeImmutable((string) $project['targetDate']));
        }

        $this->assertIsInt($project['totalCommits'] ?? null);
        $this->assertGreaterThanOrEqual(0, $project['totalCommits']);

        $eco = $project['ecoIndex'] ?? null;
        $this->assertIsArray($eco);
        $this->assertIsString($eco['grade'] ?? null);
        $this->assertContains($eco['grade'], ['A', 'B', 'C', 'D', 'E', 'F', 'G']);
        $this->assertTrue(is_int($eco['score']) || is_float($eco['score']));
        $this->assertGreaterThanOrEqual(0, $eco['score']);
        $this->assertLessThanOrEqual(100, $eco['score']);

        $team = $project['team'] ?? null;
        $this->assertIsArray($team);
        $this->assertNotEmpty($team);
        $this->assertCount(count($team), array_unique($team), 'Doublon dans project.team');
        foreach ($team as $member) {
            $this->assertIsString($member);
            $this->assertNotSame('', trim($member));
        }
    }

    public function testModuleWeightsSumTo100AndTasksAreValid(): void
    {
        $modules = $this->data['modules'] ?? null;
        $this->assertIsArray($modules);
        $this->assertNotEmpty($modules);

        $weightSum = 0;
        $moduleIds = [];
        $orders = [];
        $taskIds = [];
        $allowedStatuses = ['done', 'in_progress', 'todo'];

        foreach ($modules as $mod) {
            $this->assertIsArray($mod);
            $id = (string) ($mod['id'] ?? '');
            $this->assertNotSame('', $id);
            $this->assertArrayNotHasKey($id, $moduleIds, "ID de module dupliqué : {$id}");
            $moduleIds[$id] = true;

            $this->assertIsInt($mod['order'] ?? null);
            $orders[] = $mod['order'];

            $this->assertIsInt($mod['weight'] ?? null);
            $this->assertGreaterThan(0, $mod['weight']);
            $weightSum += $mod['weight'];

            foreach (['shortLabel', 'title', 'summary'] as $field) {
                $this->assertIsString($mod[$field] ?? null);
                $this->assertNotSame('', trim($mod[$field]));
            }

            $this->assertIsArray($mod['tags'] ?? null);
            $this->assertNotEmpty($mod['tags']);
            foreach ($mod['tags'] as $tag) {
                $this->assertIsString($tag);
                $this->assertNotSame('', trim($tag));
            }

            $this->assertIsArray($mod['tasks'] ?? null);
            $this->assertNotEmpty($mod['tasks'], "Le module {$id} ne doit pas être vide");

            foreach ($mod['tasks'] as $task) {
                $this->assertIsArray($task);
                $tid = (string) ($task['id'] ?? '');
                $this->assertNotSame('', $tid);
                $this->assertArrayNotHasKey($tid, $taskIds, "ID de tâche dupliqué : {$tid}");
                $taskIds[$tid] = true;

                $this->assertIsString($task['label'] ?? null);
                $this->assertNotSame('', trim($task['label']));

                $status = $task['status'] ?? null;
                $this->assertContains($status, $allowedStatuses, "Statut invalide sur tâche {$tid}");

                if ($status === 'in_progress' && array_key_exists('progress', $task)) {
                    $this->assertTrue(is_int($task['progress']) || is_float($task['progress']));
                    $this->assertGreaterThanOrEqual(0, $task['progress']);
                    $this->assertLessThanOrEqual(100, $task['progress']);
                }
                if ($status !== 'in_progress') {
                    $this->assertArrayNotHasKey('progress', $task, "Champ progress superflu sur tâche {$tid} ({$status})");
                }
            }
        }

        // Contrat documenté dans docs/README.md
        $this->assertSame(100, $weightSum, 'La somme des poids des modules doit égaler 100');

        sort($orders);
        $this->assertSame(range(1, count($modules)), $orders, 'Les ordres des modules doivent être consécutifs de 1 à N');
    }

    public function testMilestonesReferenceExistingModulesAndMatchHtmlSegments(): void
    {
        $moduleIds = array_column($this->data['modules'], 'id');
        $milestones = $this->data['milestones'] ?? null;
        $this->assertIsArray($milestones);
        $this->assertNotEmpty($milestones);

        $seenIds = [];
        $pcts = [];
        foreach ($milestones as $ms) {
            $id = (string) ($ms['id'] ?? '');
            $this->assertNotSame('', $id);
            $this->assertNotContains($id, $seenIds, "Jalon dupliqué : {$id}");
            $seenIds[] = $id;

            $this->assertIsInt($ms['pct'] ?? null);
            $this->assertGreaterThan(0, $ms['pct']);
            $this->assertLessThanOrEqual(100, $ms['pct']);
            $pcts[] = $ms['pct'];

            $this->assertContains($ms['moduleId'] ?? null, $moduleIds, "moduleId inconnu sur jalon {$id}");
            $this->assertIsInt($ms['threshold'] ?? null);
            $this->assertGreaterThan(0, $ms['threshold']);
            $this->assertLessThanOrEqual(100, $ms['threshold']);
            $this->assertIsString($ms['label'] ?? null);
            $this->assertNotSame('', trim($ms['label']));
        }

        $sortedPcts = $pcts;
        sort($sortedPcts);
        $this->assertSame($sortedPcts, $pcts, 'Les pourcentages de jalons doivent être croissants');
        $this->assertCount(count($pcts), array_unique($pcts), 'Les jalons doivent avoir des pourcentages distincts');

        $dom = $this->loadHtmlDom();
        $xpath = new DOMXPath($dom);
        $segNodes = $xpath->query('//*[@id="mega-segments"]//*[@data-step]');
        $this->assertInstanceOf(DOMNodeList::class, $segNodes);
        $steps = [];
        foreach ($segNodes as $node) {
            $this->assertInstanceOf(DOMElement::class, $node);
            $steps[] = (int) $node->getAttribute('data-step');
        }
        $this->assertSame($pcts, $steps, 'Les segments data-step de la barre doivent correspondre aux jalons');
    }

    public function testPillarsPartitionAllModulesAndUseDefinedCssColors(): void
    {
        $moduleIds = array_column($this->data['modules'], 'id');
        $pillars = $this->data['pillars'] ?? null;
        $this->assertIsArray($pillars);
        $this->assertNotEmpty($pillars);

        $seenIds = [];
        $coveredModules = [];
        foreach ($pillars as $pillar) {
            $id = (string) ($pillar['id'] ?? '');
            $this->assertNotSame('', $id);
            $this->assertNotContains($id, $seenIds);
            $seenIds[] = $id;

            $this->assertIsString($pillar['label'] ?? null);
            $this->assertNotSame('', trim($pillar['label']));

            $color = (string) ($pillar['color'] ?? '');
            $this->assertMatchesRegularExpression('/^[a-z]+$/', $color);
            $this->assertStringContainsString(
                ".pillar-fill.{$color}",
                $this->css,
                "Classe CSS .pillar-fill.{$color} manquante dans docs/css/style.css"
            );

            $this->assertIsArray($pillar['moduleIds'] ?? null);
            $this->assertNotEmpty($pillar['moduleIds']);
            foreach ($pillar['moduleIds'] as $mid) {
                $this->assertContains($mid, $moduleIds, "Pilier {$id} référence un module inconnu : {$mid}");
                $this->assertNotContains($mid, $coveredModules, "Module {$mid} présent dans plusieurs piliers");
                $coveredModules[] = $mid;
            }
        }

        sort($moduleIds);
        sort($coveredModules);
        $this->assertSame($moduleIds, $coveredModules, 'Les piliers doivent couvrir exactement tous les modules');
    }

    public function testPinnedHistoryAndRecentCommitsAreValidAndDescending(): void
    {
        $pinned = $this->data['pinned'] ?? null;
        $this->assertIsArray($pinned);
        foreach (['author', 'date', 'badge', 'title', 'body'] as $field) {
            $this->assertIsString($pinned[$field] ?? null);
            $this->assertNotSame('', trim($pinned[$field]));
        }
        $this->assertInstanceOf(DateTimeImmutable::class, new DateTimeImmutable($pinned['date']));

        $prevTs = PHP_INT_MAX;
        foreach ($pinned['history'] ?? [] as $entry) {
            $ts = (new DateTimeImmutable((string) $entry['date']))->getTimestamp();
            $this->assertLessThanOrEqual($prevTs, $ts, 'pinned.history doit être trié par date décroissante');
            $prevTs = $ts;
            foreach (['author', 'badge', 'title', 'body'] as $field) {
                $this->assertNotSame('', trim((string) ($entry[$field] ?? '')));
            }
        }

        $commits = $this->data['recentCommits'] ?? null;
        $this->assertIsArray($commits);
        $this->assertNotEmpty($commits);
        $prevCommitTs = PHP_INT_MAX;
        foreach ($commits as $commit) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{7,40}$/i', (string) ($commit['sha'] ?? ''));
            $ts = (new DateTimeImmutable((string) $commit['date']))->getTimestamp();
            $this->assertLessThanOrEqual($prevCommitTs, $ts, 'recentCommits doit être trié par date décroissante');
            $prevCommitTs = $ts;
            $this->assertNotSame('', trim((string) ($commit['author'] ?? '')));
            $this->assertNotSame('', trim((string) ($commit['message'] ?? '')));
        }
    }

    public function testPerspectivesAreValidAndMatchHtmlBadgeCount(): void
    {
        $perspectives = $this->data['perspectives'] ?? null;
        $this->assertIsArray($perspectives);
        $this->assertNotEmpty($perspectives);

        $seen = [];
        $featuredCount = 0;
        foreach ($perspectives as $item) {
            $id = (string) ($item['id'] ?? '');
            $this->assertNotSame('', $id);
            $this->assertNotContains($id, $seen);
            $seen[] = $id;
            foreach (['title', 'category', 'ref', 'description'] as $field) {
                $this->assertNotSame('', trim((string) ($item[$field] ?? '')));
            }
            $this->assertIsBool($item['featured'] ?? null);
            if ($item['featured']) {
                $featuredCount++;
            }
        }
        $this->assertLessThanOrEqual(1, $featuredCount);
        $this->assertStringContainsString(count($perspectives) . ' perspectives', $this->html);
    }

    public function testHtmlHasUniqueIdsValidLocalAssetsAndSafeExternalLinks(): void
    {
        $dom = $this->loadHtmlDom();
        $xpath = new DOMXPath($dom);

        // Pas d'ID dupliqué
        $idNodes = $xpath->query('//*[@id]');
        $this->assertInstanceOf(DOMNodeList::class, $idNodes);
        $ids = [];
        foreach ($idNodes as $node) {
            $this->assertInstanceOf(DOMElement::class, $node);
            $id = $node->getAttribute('id');
            $this->assertArrayNotHasKey($id, $ids, "Attribut id dupliqué dans docs/index.html : {$id}");
            $ids[$id] = true;
        }

        // Tous les IDs statiques référencés dans docs/js/app.js existent dans le HTML
        $patterns = [
            "/document\\.getElementById\\('([^']+)'\\)/",
            "/setText\\(\\s*'([^']+)'\\s*,/",
            "/\\['([a-z0-9-]+)',\\s*(?:p\\.|repoUrl)/",
            "/document\\.querySelectorAll\\('#([a-z0-9-]+)/",
        ];
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $this->js, $matches);
            foreach (array_unique($matches[1]) as $refId) {
                $this->assertArrayHasKey($refId, $ids, "ID DOM référencé dans app.js mais absent de index.html : {$refId}");
            }
        }

        // Assets locaux présents
        $this->assertStringContainsString('href="./css/style.css"', $this->html);
        $this->assertStringContainsString('src="./js/app.js"', $this->html);
        $this->assertFileExists($this->docsDir . '/css/style.css');
        $this->assertFileExists($this->docsDir . '/js/app.js');

        // Chaque lien target="_blank" doit avoir rel="noopener noreferrer"
        $blankLinks = $xpath->query('//a[@target="_blank"]');
        $this->assertInstanceOf(DOMNodeList::class, $blankLinks);
        $this->assertGreaterThan(0, $blankLinks->length);
        foreach ($blankLinks as $link) {
            $this->assertInstanceOf(DOMElement::class, $link);
            $relTokens = preg_split('/\s+/', trim($link->getAttribute('rel'))) ?: [];
            $this->assertContains('noopener', $relTokens, 'noopener manquant sur ' . $link->getAttribute('href'));
            $this->assertContains('noreferrer', $relTokens, 'noreferrer manquant sur ' . $link->getAttribute('href'));
        }
    }

    public function testFilterChipsMatchAllowedStatusesAndDocumentMissingQualiteChip(): void
    {
        $dom = $this->loadHtmlDom();
        $xpath = new DOMXPath($dom);

        $statusNodes = $xpath->query('//*[@id="status-filters"]//*[@data-status]');
        $this->assertInstanceOf(DOMNodeList::class, $statusNodes);
        foreach ($statusNodes as $node) {
            $this->assertInstanceOf(DOMElement::class, $node);
            $this->assertContains($node->getAttribute('data-status'), ['all', 'in_progress', 'todo', 'done']);
        }

        $usedTags = [];
        foreach ($this->data['modules'] as $mod) {
            foreach ($mod['tags'] as $tag) {
                $usedTags[$tag] = true;
            }
        }

        $chipTags = [];
        $tagNodes = $xpath->query('//*[@id="tag-filters"]//*[@data-tag]');
        $this->assertInstanceOf(DOMNodeList::class, $tagNodes);
        foreach ($tagNodes as $node) {
            $this->assertInstanceOf(DOMElement::class, $node);
            $tag = $node->getAttribute('data-tag');
            if ($tag === 'all') {
                continue;
            }
            $chipTags[$tag] = true;
            $this->assertArrayHasKey($tag, $usedTags, "Filtre HTML orphelin (absent de progress.json) : {$tag}");
        }

        // Documente l'absence actuelle d'un bouton filtre pour le tag « Qualité »
        $missing = array_values(array_diff(array_keys($usedTags), array_keys($chipTags)));
        $this->assertContains('Qualité', $missing);
    }

    public function testWeightedProgressFormulaInvariantsAndMarkerClusteringGap(): void
    {
        $earned = 0.0;
        $totalTasks = 0;
        $done = 0;
        $inProgress = 0;
        $todo = 0;
        $modulePcts = [];

        foreach ($this->data['modules'] as $mod) {
            $sum = 0.0;
            foreach ($mod['tasks'] as $task) {
                $totalTasks++;
                if ($task['status'] === 'done') {
                    $done++;
                    $sum += 100.0;
                } elseif ($task['status'] === 'in_progress') {
                    $inProgress++;
                    $sum += isset($task['progress']) ? max(0.0, min(100.0, (float) $task['progress'])) : 50.0;
                } else {
                    $todo++;
                }
            }
            $pct = $sum / count($mod['tasks']);
            $modulePcts[(string) $mod['id']] = $pct;
            $earned += ($pct / 100.0) * (float) $mod['weight'];
        }

        $remaining = max(0.0, 100.0 - $earned);
        $this->assertSame($totalTasks, $done + $inProgress + $todo);
        $this->assertGreaterThanOrEqual(0.0, $earned);
        $this->assertLessThanOrEqual(100.0, $earned);
        $this->assertEqualsWithDelta(100.0, $earned + $remaining, 0.0001);

        // Documente le regroupement de marqueurs dans app.js (< 8 % affiche c.items[0].pct pour tout le groupe)
        if (isset($modulePcts['auth-comptes'], $modulePcts['conception-qualite'])) {
            $this->assertLessThan(8.0, abs($modulePcts['conception-qualite'] - $modulePcts['auth-comptes']));
        }
    }

    public function testAppJsHygieneAndDocumentedStaticAnomalies(): void
    {
        $this->assertStringContainsString("'use strict';", $this->js);
        $this->assertStringContainsString('function escapeHtml(str)', $this->js);
        $this->assertStringContainsString("fetch('./data/progress.json'", $this->js);

        // Documente l'absence de try/catch autour de localStorage dans initTheme()
        $this->assertMatchesRegularExpression('/function initTheme\(\)\s*\{\s*const saved = localStorage\.getItem/', $this->js);
        // Documente l'absence de validation de schéma URL (http/https) sur c.url dans renderCommits()
        $this->assertStringContainsString('const url = c.url || (repo ? `https://github.com/${repo}/commit/${shortSha}` : \'#\');', $this->js);
        $this->assertStringNotContainsString('new URL(', $this->js);
    }

    public function testRessourcesDiagramsFromPr116AreValidAndRootDuplicateRemoved(): void
    {
        $this->assertFileDoesNotExist($this->rootDir . '/DiagrammeClasses.drawio');

        $drawioPath = $this->rootDir . '/Ressources/DiagrammeClasses.drawio';
        $this->assertFileExists($drawioPath);
        $drawio = file_get_contents($drawioPath);
        $this->assertIsString($drawio);
        $xml = simplexml_load_string($drawio);
        $this->assertInstanceOf(SimpleXMLElement::class, $xml, 'DiagrammeClasses.drawio doit être un XML valide');
        $this->assertSame('mxfile', $xml->getName());

        $pngMagic = "\x89PNG\r\n\x1a\n";
        foreach (['Ressources/DiagrammeClasses.png', 'Ressources/MCD.png'] as $relPng) {
            $path = $this->rootDir . '/' . $relPng;
            $this->assertFileExists($path);
            $header = file_get_contents($path, false, null, 0, 8);
            $this->assertSame($pngMagic, $header, "{$relPng} doit avoir un en-tête PNG valide");
        }

        $mcdLoo = $this->rootDir . '/Ressources/MCD.loo';
        $this->assertFileExists($mcdLoo);
        $this->assertGreaterThan(0, filesize($mcdLoo));
    }

    private function loadHtmlDom(): DOMDocument
    {
        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $this->html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $dom;
    }
}
