<?php

namespace App\Crawl;

// Rythme choisi par l'utilisateur : un serveur qui limite les requêtes par IP peut couper un crawl rapide,
// et chaque refus deviendrait une fausse erreur dans le rapport.
enum CrawlSpeed: string
{
    case Normal = 'normal';
    case Gentle = 'gentle';
    case Slow = 'slow';

    // Pages demandées par lot ; ralenti, le crawl va page par page.
    public function batchSize(int $normal): int
    {
        return self::Normal === $this ? $normal : 1;
    }

    // Pause entre deux lots, en millisecondes.
    public function pauseMs(): int
    {
        return match ($this) {
            self::Normal => 0,
            self::Gentle => 1_000,
            self::Slow => 5_000,
        };
    }
}
