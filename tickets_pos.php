<?php
/**
 * Produit les tickets avec le vrai code d'impression de GastroPOS. Lecture seule : aucune fonction
 * imprimer_* n'est appelée, rien n'est envoyé à une imprimante.
 * Entrée (stdin) : {"root": dossier du POS, "type": ..., "numero": ..., "jour": "AAAA-MM-JJ"}
 * Sortie (stdout) : {"tickets": [{"titre": ..., "octets": base64}]} ou {"erreur": ...}
 */
ini_set('display_errors', '0');
$in = json_decode(stream_get_contents(STDIN), true);
ob_start();
function fin($r)
{
    while (ob_get_level()) {
        ob_end_clean();
    }
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR], true)) {
        fin(['erreur' => $e['message']]);
    } elseif (ob_get_level()) {   // le POS s'arrête par die() si la base est injoignable
        fin(['erreur' => trim(strip_tags((string)ob_get_contents())) ?: 'Arrêt du code du POS.']);
    }
});

$root = rtrim($in['root'], '/\\');
require_once $root . '/src/Autoloader.php';
$config = \Pos\Core\Config::getInstance();
// Connexion directe : connexion.php du POS charge aussi des réglages d'écran inutiles ici.
$conn = sqlsrv_connect($config->getServer(), ['Database' => $config->getDatabase(), 'CharacterSet' => 'UTF-8', 'TrustServerCertificate' => true, 'LoginTimeout' => 5]);
if (!$conn) {
    fin(['erreur' => 'Connexion à la base ' . $config->getDatabase() . ' impossible : ' . (sqlsrv_errors()[0]['message'] ?? 'erreur inconnue')]);
}
$config->loadFromConnection($conn);   // les anciennes bases n'ont pas de table de réglages : valeurs par défaut

// La structure est détectée : les anciennes bases préfixent leurs tables (GASTRO_COMMANDE_ENTETE…).
function existe($conn, $table)
{
    $st = sqlsrv_query($conn, "SELECT OBJECT_ID(?) AS o", ["dbo.$table"]);
    return $st && sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)['o'] !== null;
}
$noms = null;
foreach ([['commandes', 'commande_lignes'], ['GASTRO_COMMANDE_ENTETE', 'GASTRO_COMMANDE_LIGNES']] as $paire) {
    if (existe($conn, $paire[0]) && existe($conn, $paire[1])) {
        $noms = $paire;
        break;
    }
}
if ($noms === null) {
    fin(['erreur' => 'Structure inconnue : aucune table de ventes reconnue dans ' . $config->getDatabase() . '.']);
}
define('T_VENTES', $noms[0]);
define('T_LIGNES', $noms[1]);
define('RAZ_POSSIBLE', existe($conn, 'billetage') && existe($conn, 'sessions_utilisateurs'));

/** Charge un fichier de fonctions du moteur en adaptant les noms de tables et sans le contrôle de connexion web. */
function charger($fichier)
{
    $code = preg_replace('/^.*PageGuard::requireLogin.*$/m', '', file_get_contents($fichier));
    $code = preg_replace(['/\\bcommande_lignes\\b(?=\s)/', '/\\bcommandes\\b(?=\s)/'], [T_LIGNES, T_VENTES], $code);
    eval('?>' . $code);
}
charger($root . '/www/pos/printing/imprimer_ticket_html_direct.php');
charger($root . '/www/pos/printing/recap_caissier_escpos.php');

use Pos\Services\ThermalPrinter;
use Pos\Services\TicketsPro;
use Pos\Services\JourComptable;

function lire($conn, $sql, $params = [])
{
    $st = sqlsrv_query($conn, $sql, $params);
    if ($st === false) {
        fin(['erreur' => sqlsrv_errors()[0]['message']]);
    }
    $r = [];
    while ($l = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)) {
        $r[] = $l;
    }
    return $r;
}

$tickets = [];
function ajout(&$tickets, $titre, $octets)
{
    if (is_string($octets) && $octets !== '') {
        $tickets[] = ['titre' => $titre, 'octets' => base64_encode($octets)];
    }
}

/** RAZ globale : mêmes requêtes et même formule que le récapitulatif caissier, sur toutes les sessions de la RAZ. */
function raz_globale($conn, $b, $jourFr, $jour = null)
{
    // Sans la colonne raz_id, les sessions d'une clôture sont liées par billetage_id.
    $cond = $jour !== null ? '' : (lire($conn, "SELECT COL_LENGTH('dbo.sessions_utilisateurs', 'raz_id') AS c")[0]['c'] === null
        ? 's.billetage_id = ' . (int)$b['id']
        : JourComptable::conditionSessions($b['num_pv'], $b['caisse'], (int)$b['id'], 'global', ''));
    // Périmètre : les sessions de la clôture, ou le jour et la caisse quand la base n'a pas de sessions.
    $perimetre = $jour === null ? "E.session_id IN (SELECT s.id FROM sessions_utilisateurs s WHERE $cond)"
        : "CONVERT(DATE, E.date_paiement) = '" . date('Ymd', strtotime($jour)) . "' AND E.caisse = '" . str_replace("'", "''", $b['caisse']) . "'";
    $base = "FROM " . T_LIGNES . " L INNER JOIN " . T_VENTES . " E ON E.num_piece=L.num_piece
        LEFT JOIN F_ARTICLE A ON A.AR_Ref=L.ref_article LEFT JOIN F_CATALOGUE C ON C.CL_No=A.CL_No1
        WHERE $perimetre AND E.etat=1 AND E.point_de_vente=?";
    $p = [$b['num_pv']];
    $produits = lire($conn, "SELECT C.CL_Intitule AS categorie, L.design_article, MAX(L.Pu) AS pu, SUM(L.quantite) AS qte, SUM("
        . \Pos\Services\OffertPolicy::montantLigneSql('L') . ") AS montant $base GROUP BY C.CL_Intitule, L.ref_article, L.design_article ORDER BY categorie, montant DESC", $p);
    $lignes = [];
    $cats = [];
    foreach ($produits as $x) {
        $cats[trim((string)$x['categorie']) ?: 'Autres'][] = $x;
    }
    $total = 0.0;
    foreach ($cats as $nom => $liste) {
        $lignes[] = ['type' => 'famille', 'designation' => $nom];
        $q = 0.0;
        $m = 0.0;
        foreach ($liste as $x) {
            $q += (float)$x['qte'];
            $m += (float)$x['montant'];
            $lignes[] = ['type' => 'article', 'designation' => $x['design_article'], 'pu' => recap_montant($x['pu']),
                'qte' => (float)$x['qte'], 'montant' => recap_montant($x['montant'])];
        }
        $lignes[] = ['type' => 'soustotal', 'qte' => $q, 'montant' => recap_montant($m)];
        $total += $m;
    }
    $somme = function ($filtre) use ($conn, $base, $p) {
        return (float)(lire($conn, "SELECT SUM(L.montant) AS t $base AND $filtre", $p)[0]['t'] ?? 0);
    };
    $modes = [];
    foreach (['Mvola' => 'Mvola', 'Airtel Money' => 'Airtel', 'Orange Money' => 'Orange', 'Chèque' => 'Cheque', 'TPE / Carte' => 'TPE', 'En compte' => 'billet'] as $lib => $cle) {
        $modes[$lib] = $somme("E.type_paiement LIKE '%$cle%'");
    }
    $offert = function ($filtre) use ($conn, $base, $p) {
        return (float)(lire($conn, "SELECT SUM(L.quantite*L.Pu) AS t $base AND L.offert=1 AND $filtre", $p)[0]['t'] ?? 0);
    };
    $especes = $total - array_sum($modes);
    // Espèces comptées : billetages des caissiers couverts par la RAZ et billetage global.
    $compte = $jour !== null ? 0.0 : (float)(lire($conn, "SELECT SUM(Total) AS t FROM billetage WHERE id = ? OR session_id IN (SELECT id FROM sessions_utilisateurs s WHERE $cond)",
        [(int)$b['id']])[0]['t'] ?? 0);
    $liste = [];
    foreach ($modes as $lib => $v) {
        $liste[] = [$lib, recap_montant($v)];
    }
    $liste[] = ['Offert 50 %', recap_montant($offert('L.montant<>0') / 2)];
    $liste[] = ['Offert 100 %', recap_montant($offert('L.montant=0'))];
    return TicketsPro::rapportToutesCaisses(['entreprise' => \Pos\Core\Config::getInstance()->getNomEntreprise(), 'caissier' => trim((string)($b['vendeur'] ?? 'Tous')),
        'caisse' => (string)$b['caisse'], 'pv' => (string)$b['num_pv'], 'date1' => $jourFr, 'date2' => $jourFr, 'total_ventes' => recap_montant($total),
        'modes' => $liste, 'especes' => recap_montant($especes), 'billetage' => $jour !== null ? 'non saisi' : recap_montant($compte), 'ecart' => $jour !== null ? '—' : recap_montant($compte - $especes)], $lignes);
}

try {
    $type = $in['type'];
    $numero = trim((string)($in['numero'] ?? ''));
    if ($type === 'raz') {
        $jour = $in['jour'] ?: JourComptable::jour();
        $jourFr = date('d/m/Y', strtotime($jour));
        if (!RAZ_POSSIBLE) {   // ancienne base : ventes payées du jour par caisse, sans comptage ni écart
            $caisses = lire($conn, "SELECT DISTINCT caisse, point_de_vente AS num_pv FROM " . T_VENTES
                . " WHERE etat = 1 AND CONVERT(DATE, date_paiement) = CONVERT(DATE, ?) ORDER BY caisse", [$jour]);
            foreach ($caisses as $c) {
                ajout($tickets, 'Récapitulatif caisse ' . $c['caisse'] . ' (sans comptage)', raz_globale($conn, $c, $jourFr, $jour));
            }
            if (!$tickets) {
                fin(['erreur' => "Aucune vente payée le $jourFr."]);
            }
            fin(['tickets' => $tickets]);
        }
        // Base sans clôture par caissier (colonne portee absente) : toutes les RAZ sont globales.
        $portee = lire($conn, "SELECT COL_LENGTH('dbo.billetage', 'portee') AS c")[0]['c'] === null ? "'global'" : 'b.portee';
        $bils = lire($conn, "SELECT b.id, b.num_pv, b.vendeur, b.caisse, $portee AS portee FROM billetage b
            WHERE b.session_id IN (SELECT s.id FROM sessions_utilisateurs s WHERE s.jour_comptable = CONVERT(DATE, ?))
               OR (b.session_id IS NULL AND CONVERT(DATE, b.date_save) = CONVERT(DATE, ?)) ORDER BY b.caisse, b.id", [$jour, $jour]);
        foreach ($bils as $b) {
            if ($b['portee'] === 'caissier') {
                $_GET['id_farany'] = (string)$b['id'];
                ajout($tickets, 'RAZ de ' . trim($b['vendeur']) . ' (caisse ' . $b['caisse'] . ')',
                    recap_caissier_octets($conn, $b['caisse'], $b['num_pv'], $b['vendeur'], $jourFr, $jourFr));
            } else {
                ajout($tickets, 'RAZ globale (caisse ' . $b['caisse'] . ')', raz_globale($conn, $b, $jourFr));
            }
        }
        if (!$tickets) {
            fin(['erreur' => "Aucune RAZ enregistrée le $jourFr."]);
        }
    } else {
        $r = $numero === ''
            ? lire($conn, "SELECT TOP 1 * FROM " . T_VENTES . " WHERE etat = 1 ORDER BY date_paiement DESC")
            : lire($conn, "SELECT TOP 1 * FROM " . T_VENTES . " WHERE num_piece = ? OR CAST(num_ticket AS NVARCHAR(30)) = ? ORDER BY date_commande DESC", [$numero, $numero]);
        if (!$r) {
            fin(['erreur' => "Vente introuvable : $numero"]);
        }
        $entete = $r[0];
        $quand = $entete['date_paiement'] ?: $entete['date_commande'];
        if ($quand instanceof DateTimeInterface) {   // réimpression : date de la vente, pas celle d'aujourd'hui
            $entete['date_ticket'] = $quand->format('d/m/Y H:i:s');
            $entete['date_origine'] = $quand->format('d/m/Y');
        }
        $lignes = bon_lignes_commande($conn, $entete['num_piece']);
        if (!$lignes) {
            fin(['erreur' => 'Cette vente n’a aucune ligne.']);
        }
        $imp = new ThermalPrinter('APERCU');
        $veut = function ($t) use ($type) {
            return $type === 'tous' || $type === $t;
        };
        if ($veut('vente')) {
            ajout($tickets, 'Ticket de vente', $imp->buildReceipt($entete, $lignes));
        }
        if ($veut('duplicata')) {
            ajout($tickets, 'Duplicata', $imp->buildReceipt(['is_duplicata' => true] + $entete, $lignes));
        }
        if ($veut('addition')) {
            ajout($tickets, 'Addition', bon_contenu_escpos($entete, 'ADDITION', $lignes));
        }
        if ($veut('bons')) {
            foreach (bon_repartition($conn, $entete['num_piece']) as $bon) {
                ajout($tickets, 'Bon ' . $bon['groupe']['nom'], bon_contenu_escpos($entete, $bon['groupe']['nom'], $bon['lignes']));
            }
        }
        if ($veut('glace')) {
            ajout($tickets, 'Bon glace', $imp->buildIceCreamOrder($entete, $lignes));
        }
        if (!$tickets) {
            fin(['erreur' => "Aucun ticket de ce type pour cette vente."]);
        }
    }
    fin(['tickets' => $tickets]);
} catch (\Throwable $e) {
    fin(['erreur' => $e->getMessage()]);
}
