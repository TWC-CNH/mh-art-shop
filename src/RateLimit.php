<?php
declare(strict_types=1);

namespace App;

/**
 * Begrenzung von Versuchen je Zweck und Schlüssel (IP-Adresse, E-Mail) in einem Zeitfenster.
 * Gespeichert werden nur Zeitpunkte unter einem geheimen Hash, nie IP oder E-Mail im Klartext.
 * Fällt die Datenbank aus, wird nicht blockiert: Kaufen und Widerrufen sollen dann trotzdem gehen.
 */
final class RateLimit
{
    /**
     * IP-Adresse des Besuchers: REMOTE_ADDR. Nur wenn die Anfrage von einem eingetragenen Proxy kommt
     * (TRUSTED_PROXIES, kommagetrennt), wird der erste Eintrag aus X-Forwarded-For genommen.
     * Ohne diese Prüfung könnte jeder Besucher seine IP im Header frei wählen und die Begrenzung umgehen.
     */
    public static function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unbekannt');
        $trusted = array_filter(array_map('trim', explode(',', Env::get('TRUSTED_PROXIES'))));
        if ($trusted && in_array($remote, $trusted, true)) {
            // Von rechts lesen: Jeder Proxy hängt die Adresse seines Absenders hinten an, die linken Einträge
            // kann der Besucher selbst setzen. Die erste nicht vertrauenswürdige Adresse von rechts ist der Besucher.
            $chain = array_reverse(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
            foreach ($chain as $addr) {
                if (!filter_var($addr, FILTER_VALIDATE_IP)) {
                    break;
                }
                if (!in_array($addr, $trusted, true)) {
                    return $addr;
                }
            }
        }
        return $remote;
    }

    /** Zwecke ohne Personenbezug: Schlüssel als einfacher Hash, damit ein Wechsel des DATA_ENCRYPTION_KEY laufende Käufe nicht trifft. */
    private const PLAIN_BUCKETS = ['abbruch', 'checkout-zu'];

    private static function key(string $bucket, string $id): string
    {
        return in_array($bucket, self::PLAIN_BUCKETS, true)
            ? hash('sha256', 'rl|' . $bucket . '|' . $id)
            : Crypto::pseudonym($id, 'rl|' . $bucket);
    }

    /** Fenstergrenze mit der Uhr der Datenbank (sie schreibt auch die Zeitpunkte), nicht mit der von PHP. */
    private static function since(int $windowSec): string
    {
        return (string) Db::one('SELECT UTC_TIMESTAMP(3) - INTERVAL ? SECOND AS t', [$windowSec])['t'];
    }

    /** Anzahl der Versuche im Fenster, ohne einen neuen zu zählen. */
    public static function attempts(string $bucket, string $id, int $windowSec): int
    {
        try {
            $r = Db::one('SELECT COUNT(*) AS n FROM rate_limits WHERE bucket = ? AND schluessel = ? AND zeitpunkt > ?', [$bucket, self::key($bucket, $id), self::since($windowSec)]);
            return (int) ($r['n'] ?? 0);
        } catch (\Throwable $e) {
            Log::warn('Rate-Limit nicht lesbar: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Zählt einen Versuch. Ist das Limit im Fenster erreicht, wird nicht gezählt.
     * @return array{ok: bool, retryAfter: int}
     */
    public static function hit(string $bucket, string $id, int $limit, int $windowSec, bool $strict = false): array
    {
        try {
            // Atomar auch bei vielen gleichzeitigen Anfragen: erst eintragen, dann zählen, wie viele Einträge
            // im Fenster bis einschließlich des eigenen (nach ID) existieren. Liegt der eigene Eintrag jenseits
            // des Limits, wird er wieder entfernt und abgelehnt. So kommen höchstens $limit Anfragen durch.
            $k = self::key($bucket, $id);
            // Zusätzlich je Schlüssel sperren: InnoDB vergibt IDs nicht immer in Commit-Reihenfolge, ohne Sperre
            // könnten bei parallelen Anfragen einzelne mehr durchrutschen
            $lock = 'mh-rl-' . substr($k, 0, 48);
            if ((int) (Db::one('SELECT GET_LOCK(?, 5) AS l', [$lock])['l'] ?? 0) !== 1) {
                // Sperre nicht bekommen (Datenbankproblem oder extreme Last): wie bei jedem Datenbankfehler nicht blockieren –
                // Kaufen und Widerrufen müssen dann trotzdem gehen
                // Ausnahme $strict (Atelier-Login): dort lieber kurz ablehnen als ungezählte Passwortversuche zulassen
                Log::warn("Rate-Limit: Sperre für $bucket nicht erhalten, Anfrage " . ($strict ? 'abgelehnt' : 'ohne Zählung durchgelassen'));
                return ['ok' => !$strict, 'retryAfter' => $strict ? 5 : 0, 'error' => true];
            }
            try {
                return self::hitLocked($bucket, $k, $limit, $windowSec);
            } finally {
                Db::one('SELECT RELEASE_LOCK(?) AS l', [$lock]);
            }
        } catch (\Throwable $e) {
            Log::warn('Rate-Limit nicht speicherbar: ' . $e->getMessage());
            return ['ok' => !$strict, 'retryAfter' => $strict ? 5 : 0, 'error' => true];
        }
    }

    /** @return array{ok: bool, retryAfter: int, id?: int} */
    private static function hitLocked(string $bucket, string $k, int $limit, int $windowSec): array
    {
        $since = self::since($windowSec);
        Db::run('INSERT INTO rate_limits (bucket, schluessel, zeitpunkt) VALUES (?, ?, UTC_TIMESTAMP(3))', [$bucket, $k]);
        $mine = Db::lastId();
        $pos = (int) Db::one('SELECT COUNT(*) AS n FROM rate_limits WHERE bucket = ? AND schluessel = ? AND zeitpunkt > ? AND id <= ?', [$bucket, $k, $since, $mine])['n'];
        if ($pos > $limit) {
            Db::run('DELETE FROM rate_limits WHERE id = ?', [$mine]);
            $first = Db::one('SELECT MIN(zeitpunkt) AS t FROM rate_limits WHERE bucket = ? AND schluessel = ? AND zeitpunkt > ?', [$bucket, $k, $since]);
            $wait = Db::one('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(3), ? + INTERVAL ? SECOND) AS s', [$first['t'] ?? null, $windowSec])['s'] ?? null;
            return ['ok' => false, 'retryAfter' => max(1, (int) ($wait ?? $windowSec))];
        }
        return ['ok' => true, 'retryAfter' => 0, 'id' => $mine];
    }

    /** Einen einzelnen gezählten Versuch zurücknehmen (z. B. wenn die Aktion doch nicht stattfand). */
    public static function undo(?int $entryId): void
    {
        if ($entryId) {
            try {
                Db::run('DELETE FROM rate_limits WHERE id = ?', [$entryId]);
            } catch (\Throwable $e) {
                Log::warn('Rate-Limit nicht zurücknehmbar: ' . $e->getMessage());
            }
        }
    }

    /** IDs aller gezählten Versuche eines Zwecks im Fenster, gleich welcher Schlüssel. @return list<int> */
    public static function bucketIds(string $bucket, int $windowSec): array
    {
        try {
            return array_map(fn ($r) => (int) $r['id'], Db::all('SELECT id FROM rate_limits WHERE bucket = ? AND zeitpunkt > UTC_TIMESTAMP(3) - INTERVAL ? SECOND', [$bucket, $windowSec]));
        } catch (\Throwable $e) {
            Log::warn('Rate-Limit nicht lesbar: ' . $e->getMessage());
            return [];
        }
    }

    /** IDs der gezählten Versuche im Fenster (z. B. um gezielt eigene zurückzunehmen). @return list<int> */
    public static function ids(string $bucket, string $id, int $windowSec): array
    {
        try {
            return array_map(fn ($r) => (int) $r['id'], Db::all('SELECT id FROM rate_limits WHERE bucket = ? AND schluessel = ? AND zeitpunkt > UTC_TIMESTAMP(3) - INTERVAL ? SECOND', [$bucket, self::key($bucket, $id), $windowSec]));
        } catch (\Throwable $e) {
            Log::warn('Rate-Limit nicht lesbar: ' . $e->getMessage());
            return [];
        }
    }

    public static function reset(string $bucket, string $id): void
    {
        try {
            Db::run('DELETE FROM rate_limits WHERE bucket = ? AND schluessel = ?', [$bucket, self::key($bucket, $id)]);
        } catch (\Throwable $e) {
            Log::warn('Rate-Limit nicht zurücksetzbar: ' . $e->getMessage());
        }
    }

    /** Alte Einträge löschen (Cron). Längstes Fenster ist ein Tag. */
    public static function purge(): int
    {
        return Db::run('DELETE FROM rate_limits WHERE zeitpunkt < ?', [self::since(2 * 86400)]);
    }
}
