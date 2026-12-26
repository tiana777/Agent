<?php
/**
 * POS - Regroupements de bons de commande.
 *
 * Un regroupement = un bon : son nom est le titre imprimé (« BON CUISINE »), il sort sur une ou
 * plusieurs imprimantes Windows. Chaque famille d'articles (F_ARTICLE.FA_CodeFamille) appartient
 * à un seul regroupement ; une famille non classée part dans le regroupement par défaut.
 * Réglé dans admin_bons.php, stocké dans bon_groupes / bon_groupe_imprimantes / bon_familles.
 * Le ticket facture n'est pas concerné : il sort toujours sur l'imprimante de caisse (printer_cash).
 */
namespace Pos\Services;

use Pos\Core\Config;
use Pos\Core\Database;

class BonGroupes
{
    const NOM_REGEX = '/^[A-Z0-9][A-Z0-9 _-]{0,15}$/'; // « BON » + nom tient sur une ligne en double largeur
    const IMPRIMANTE_REGEX = '/^[A-Za-z0-9 _().\\\\-]{1,80}$/';

    private static $cache = null;

    /**
     * Réglage complet : array('groupes' => array(id => groupe), 'familles' => array(FAMILLE => id), 'defaut' => id|null).
     * Un groupe : id, nom, actif (bool), par_defaut (bool), ordre, imprimantes (liste de noms Windows).
     * Si les tables sont absentes (migration 005 non passée), renvoie l'ancien découpage écrit en dur.
     */
    public static function charger()
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $cfg = self::lireBase();
        if ($cfg === null) {
            error_log('[POS BONS] Regroupements illisibles en base : découpage par défaut utilisé.');
            $cfg = self::decoupageParDefaut();
        }
        self::$cache = $cfg;
        return $cfg;
    }

    /** À appeler après une modification du réglage dans la même requête. */
    public static function viderCache()
    {
        self::$cache = null;
    }

    private static function lireBase()
    {
        try {
            $db = Database::getInstance();
            $groupesRows = $db->query(
                'SELECT id, nom, actif, par_defaut, ordre FROM dbo.bon_groupes ORDER BY ordre, nom'
            );
            $imprRows = $db->query('SELECT groupe_id, imprimante FROM dbo.bon_groupe_imprimantes ORDER BY imprimante');
            $famRows = $db->query('SELECT famille, groupe_id FROM dbo.bon_familles');
        } catch (\Exception $e) {
            error_log('[POS BONS] ' . $e->getMessage());
            return null;
        }
        if (!is_array($groupesRows) || !is_array($imprRows) || !is_array($famRows) || count($groupesRows) === 0) {
            return null;
        }
        $cfg = ['groupes' => [], 'familles' => [], 'defaut' => null];
        foreach ($groupesRows as $r) {
            $id = (int)$r['id'];
            $cfg['groupes'][$id] = [
                'id' => $id,
                'nom' => (string)$r['nom'],
                'actif' => (int)$r['actif'] === 1,
                'par_defaut' => (int)$r['par_defaut'] === 1,
                'ordre' => (int)$r['ordre'],
                'imprimantes' => [],
            ];
            if ((int)$r['par_defaut'] === 1 && $cfg['defaut'] === null) {
                $cfg['defaut'] = $id;
            }
        }
        foreach ($imprRows as $r) {
            $id = (int)$r['groupe_id'];
            if (isset($cfg['groupes'][$id])) {
                $cfg['groupes'][$id]['imprimantes'][] = (string)$r['imprimante'];
            }
        }
        foreach ($famRows as $r) {
            $id = (int)$r['groupe_id'];
            if (isset($cfg['groupes'][$id])) {
                $cfg['familles'][self::normaliserFamille($r['famille'])] = $id;
            }
        }
        return $cfg;
    }

    /** Ancien découpage (avant l'écran de réglage) : sert de secours si la base est illisible. */
    public static function decoupageParDefaut()
    {
        $config = Config::getInstance();
        $defs = [
            ['CUISINE', $config->getPrinter('cook'), ['CUISINE', 'SNACK', 'PATISSERIE', 'DIVERS']],
            ['PIZZA', $config->getPrinter('pizza'), ['PIZZA', 'PIZZAGM', 'PIZZAPM']],
            ['GLACE', $config->getPrinter('cash'), ['GLACE', 'GLACE1', 'AIRMAD']],
            ['BOISSON', $config->getPrinter('cash'), ['BOISSONS']],
        ];
        $cfg = ['groupes' => [], 'familles' => [], 'defaut' => 1];
        foreach ($defs as $i => $def) {
            $id = $i + 1;
            $cfg['groupes'][$id] = [
                'id' => $id, 'nom' => $def[0], 'actif' => true, 'par_defaut' => $id === 1,
                'ordre' => $id, 'imprimantes' => [$def[1]],
            ];
            foreach ($def[2] as $famille) {
                $cfg['familles'][$famille] = $id;
            }
        }
        return $cfg;
    }

    public static function normaliserFamille($famille)
    {
        return strtoupper(trim((string)$famille));
    }

    /** Regroupement d'une famille : le sien, sinon le regroupement par défaut (null s'il n'y en a pas). */
    public static function groupeDeFamille($cfg, $famille)
    {
        $famille = self::normaliserFamille($famille);
        if (isset($cfg['familles'][$famille])) {
            return $cfg['familles'][$famille];
        }
        return $cfg['defaut'];
    }

    /** Regroupement dont le nom est donné (insensible à la casse), ou null. */
    public static function groupeParNom($cfg, $nom)
    {
        $nom = strtoupper(trim((string)$nom));
        foreach ($cfg['groupes'] as $id => $g) {
            if ($g['nom'] === $nom) {
                return $id;
            }
        }
        return null;
    }

    /**
     * Imprimantes réelles d'un regroupement. En test, POS_PRINTER_BONS remplace toutes les imprimantes
     * de bons (aucun bon ne sort sur une vraie imprimante).
     */
    public static function imprimantesEffectives($groupe)
    {
        $override = getenv('POS_PRINTER_BONS');
        if ($override !== false && $override !== '') {
            return [$override];
        }
        $liste = array_values(array_unique($groupe['imprimantes']));
        $caisse = \Pos\Core\Config::getInstance()->getPrinter('cash');
        $installees = self::imprimantesWindowsCache();
        if ($installees) {
            // Imprimante absente de Windows : son bon sort sur l'imprimante de caisse.
            $presentes = array_flip(array_map('strtolower', $installees));
            $liste = array_values(array_filter($liste, function ($nom) use ($presentes) {
                return isset($presentes[strtolower($nom)]);
            }));
            if (!$liste) {
                return [$caisse];
            }
        }
        return $liste ? $liste : [$caisse];
    }

    /** Fichier de cache de la liste Windows (Get-Printer prend environ une seconde : pas à chaque ticket). */
    private static function fichierCacheImprimantes()
    {
        return \Pos\Core\Config::getInstance()->getTempDir() . DIRECTORY_SEPARATOR . 'pos_imprimantes_windows.json';
    }

    /** Imprimantes Windows, gardées 30 secondes. Vide si la liste est introuvable : aucun filtrage dans ce cas. */
    public static function imprimantesWindowsCache()
    {
        $f = self::fichierCacheImprimantes();
        if (is_file($f) && time() - filemtime($f) < 30) {
            $noms = json_decode((string)@file_get_contents($f), true);
            if (is_array($noms)) {
                return $noms;
            }
        }
        $noms = self::imprimantesWindows();
        @file_put_contents($f, json_encode($noms));
        return $noms;
    }

    public static function viderCacheImprimantes()
    {
        @unlink(self::fichierCacheImprimantes());
    }

    public static function nomValide($nom)
    {
        return (bool)preg_match(self::NOM_REGEX, (string)$nom);
    }

    public static function imprimanteValide($nom)
    {
        return (bool)preg_match(self::IMPRIMANTE_REGEX, (string)$nom);
    }

    /** Imprimantes installées sur ce PC (Get-Printer). Liste vide si PowerShell ne répond pas. */
    public static function imprimantesWindows()
    {
        if (stripos(PHP_OS, 'WIN') !== 0 || !function_exists('shell_exec')) {
            return [];
        }
        $sortie = @shell_exec('powershell.exe -NoProfile -NonInteractive -Command "Get-Printer | Select-Object -ExpandProperty Name" 2>NUL');
        if (!is_string($sortie)) {
            return [];
        }
        $noms = [];
        foreach (preg_split('/\r?\n/', $sortie) as $ligne) {
            $ligne = trim($ligne);
            if ($ligne !== '' && self::imprimanteValide($ligne)) {
                $noms[$ligne] = true;
            }
        }
        $noms = array_keys($noms);
        natcasesort($noms);
        return array_values($noms);
    }
}
