<?php

declare(strict_types=1);

/**
 * Pure helper functions for deferred delivery ("Vorhalten") in Meldungszentrale.
 */
class MZNachreichenGuard
{
    public const VORHALTEN_GRUENDE = [
        'keine_praesenz',
        'nicht_anwesend',
        'ruhezeit',
        'dnd',
    ];

    public static function istVorhalteGrund(string $grund): bool
    {
        return in_array($grund, self::VORHALTEN_GRUENDE, true);
    }

    public static function vorhaltenInitialisieren(array $opt, int $erstellt, int $gueltigBis): array
    {
        $aktiv = (bool)($opt['vorhalten'] ?? false);
        $einmalImHaus = array_key_exists('vorhaltenEinmalImHaus', $opt)
            ? (bool)$opt['vorhaltenEinmalImHaus']
            : true;
        $vorhaltenSek = (int)($opt['vorhaltenSekunden'] ?? 0);
        $bis = $vorhaltenSek > 0 ? min($gueltigBis, $erstellt + $vorhaltenSek) : $gueltigBis;

        return [
            'aktiv'        => $aktiv,
            'einmalImHaus' => $einmalImHaus,
            'bis'          => $bis,
            'kanaele'      => [],
        ];
    }

    public static function kanalVormerken(
        array $vorhalten,
        string $kanalKey,
        string $grund,
        string $lebensdauer,
        int $jetzt
    ): array {
        if (empty($vorhalten['aktiv'])) {
            return $vorhalten;
        }
        if ($jetzt > (int)($vorhalten['bis'] ?? 0)) {
            return $vorhalten;
        }
        if (strtolower(trim($lebensdauer)) !== 'fluechtig') {
            return $vorhalten;
        }
        if (!self::istVorhalteGrund($grund)) {
            return $vorhalten;
        }

        $kanaele = is_array($vorhalten['kanaele'] ?? null) ? $vorhalten['kanaele'] : [];
        $seit = isset($kanaele[$kanalKey]['seit']) ? (int)$kanaele[$kanalKey]['seit'] : $jetzt;
        $kanaele[$kanalKey] = [
            'grund' => $grund,
            'seit'  => $seit,
        ];
        $vorhalten['kanaele'] = $kanaele;

        return $vorhalten;
    }

    public static function kanalZugestellt(array $vorhalten, string $kanalKey, string $adressierung): array
    {
        $kanaele = is_array($vorhalten['kanaele'] ?? null) ? $vorhalten['kanaele'] : [];
        unset($kanaele[$kanalKey]);

        $einmalImHaus = array_key_exists('einmalImHaus', $vorhalten)
            ? (bool)$vorhalten['einmalImHaus']
            : true;
        if ($einmalImHaus && $adressierung === 'zone') {
            $kanaele = [];
        }

        $vorhalten['kanaele'] = $kanaele;

        return $vorhalten;
    }

    public static function bereinigeAbgelaufene(array $vorhalten, int $jetzt): array
    {
        if (empty($vorhalten['aktiv']) || $jetzt > (int)($vorhalten['bis'] ?? 0)) {
            $vorhalten['kanaele'] = [];
        }
        if (!is_array($vorhalten['kanaele'] ?? null)) {
            $vorhalten['kanaele'] = [];
        }

        return $vorhalten;
    }

    public static function sortiereKandidaten(array $meldungen, array $dringlichkeitMap): array
    {
        $kandidaten = [];
        foreach ($meldungen as $m) {
            if (!is_array($m)) {
                continue;
            }
            $vh = is_array($m['vorhalten'] ?? null) ? $m['vorhalten'] : [];
            if (empty($vh['aktiv']) || empty($vh['kanaele']) || !is_array($vh['kanaele'])) {
                continue;
            }
            $kandidaten[] = $m;
        }

        usort($kandidaten, static function (array $a, array $b) use ($dringlichkeitMap): int {
            $da = (int)($dringlichkeitMap[(string)($a['dringlichkeit'] ?? 'normal')] ?? 1);
            $db = (int)($dringlichkeitMap[(string)($b['dringlichkeit'] ?? 'normal')] ?? 1);
            if ($da !== $db) {
                return $db <=> $da;
            }
            return ((int)($a['erstellt'] ?? 0)) <=> ((int)($b['erstellt'] ?? 0));
        });

        return $kandidaten;
    }

    public static function naechstesRuheEnde(string $ruheVon, string $ruheBis, int $jetzt): int
    {
        $von = trim($ruheVon);
        $bis = trim($ruheBis);
        if ($von === '' || $bis === '' || $von === $bis) {
            return 0;
        }
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $bis, $m)) {
            return 0;
        }
        $h = (int)$m[1];
        $min = (int)$m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
            return 0;
        }
        $heuteStart = mktime(0, 0, 0, (int)date('n', $jetzt), (int)date('j', $jetzt), (int)date('Y', $jetzt));
        if ($heuteStart === false) {
            return 0;
        }
        $kandidat = $heuteStart + $h * 3600 + $min * 60;
        if ($kandidat <= $jetzt) {
            $kandidat += 86400;
        }
        return $kandidat;
    }

    /**
     * Returns true if at least one addressed recipient is present (true) or
     * has no presence sensor / fail-open (null), or if no recipients are specified.
     * Returns false only when all addressed recipients are explicitly absent (false).
     *
     * @param array<int, ?bool> $empfaengerZustaende
     */
    public static function empfaengerAnwesendFuerZone(array $empfaengerZustaende): bool
    {
        if (count($empfaengerZustaende) === 0) {
            return true;
        }
        foreach ($empfaengerZustaende as $zustand) {
            if ($zustand !== false) {
                return true;
            }
        }
        return false;
    }
}
