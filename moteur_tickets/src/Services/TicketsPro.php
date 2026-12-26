<?php
namespace Pos\Services;

use Pos\Core\Config;

/**
 * Mise en page des tickets de l'application, dessinée comme une image (80 mm, noir et blanc) :
 * ticket de vente, addition, bons de préparation, rapport de caisse (RAZ).
 * Chaque fonction renvoie les octets ESC/POS, ou null si le dessin est impossible (le ticket texte d'origine
 * sert alors de secours). Un modèle de l'éditeur de tickets, s'il est affecté, passe avant (voir TicketModeles).
 */
class TicketsPro
{
    private static function ok()
    {
        return function_exists('imagettftext') && TicketModeles::police('Arial', false, false) !== null;
    }

    /** Nombre déjà formaté (texte) gardé tel quel ; nombre brut formaté « 12 345 ». */
    private static function nombre($v)
    {
        return is_numeric($v) ? TicketModeles::montant($v) : trim((string)$v);
    }

    private static function heure($h)
    {
        return substr((string)$h, 0, 5);
    }

    private static function chemin($relatif)
    {
        try {
            return rtrim(str_replace('\\', '/', Config::getInstance()->getWwwRoot()), '/') . '/pos/' . ltrim($relatif, '/');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** En-tête : titre (entreprise) toujours en haut, puis logo à gauche et numéro du ticket en très grand à droite. */
    private static function entete(TicketCanvas $c, array $d, $libelleNumero = 'TICKET N°')
    {
        $c->paragraphe($d['entreprise'], 38, true, 'c', TicketCanvas::MARGE, null, 1.2);
        $coord = [];
        if ($d['adresse'] !== '') {
            $coord[] = $d['adresse'];
        }
        $ville = trim($d['ville'] . ($d['telephone'] !== '' ? '  ·  ' . $d['telephone'] : ''), ' ·');
        if ($ville !== '') {
            $coord[] = $ville;
        }
        foreach ($coord as $l) {
            $c->paragraphe($l, 22, false, 'c', TicketCanvas::MARGE, null, 1.25);
        }
        $c->espace(10);
        $y0 = $c->y;
        $logo = $c->logo(self::chemin('photos/logo_facture.jpg'), TicketCanvas::MARGE, $y0, 112);
        $px = 22;
        $c->ecrire($libelleNumero, TicketCanvas::W - TicketCanvas::MARGE - $c->largeurTexte($libelleNumero, $px, true), $y0 + 4, $px, true);
        $num = (string)$d['numero'];
        $taille = 92;
        while ($taille > 40 && $c->largeurTexte($num, $taille, true) > 330) {
            $taille -= 6;
        }
        $c->ecrire($num, TicketCanvas::W - TicketCanvas::MARGE - $c->largeurTexte($num, $taille, true), $y0 + 24, $taille, true);
        $c->y = $y0 + max($logo ? $logo[1] : 0, 24 + (int)($taille * 1.15)) + 8;
    }

    /** Lignes d'articles d'un ticket client : quantité, désignation, montant à droite. */
    private static function articlesClient(TicketCanvas $c, array $lignes, $prix, $px = 22)
    {
        $nb = count($lignes);
        foreach ($lignes as $i => $a) {
            $y0 = $c->y;
            $q = $a['qte'] . ' ×';
            $c->ecrire($q, 96 - $c->largeurTexte($q, $px, true), $y0, $px, true);
            $droite = $prix ? TicketModeles::montant($a['montant']) : '';
            $wd = $droite !== '' ? $c->largeurTexte($droite, $px, true) : 0;
            if ($droite !== '') {
                $c->ecrire($droite, TicketCanvas::W - TicketCanvas::MARGE - $wd, $y0, $px, true);
            }
            $noms = $c->decouper($a['design'], $px, false, TicketCanvas::W - TicketCanvas::MARGE - 110 - ($wd ? $wd + 14 : 0));
            foreach ($noms as $n) {
                $c->ecrire($n, 110, $c->y, $px);
                $c->y += (int)round($px * 1.25);
            }
            $qte = (float)$a['qte'];
            if ($prix && $qte > 1) {
                $c->ecrire(TicketModeles::montant($a['montant'] / $qte) . ' l’unité', 110, $c->y - 2, $px - 8);
                $c->y += (int)round(($px - 8) * 1.25);
            }
            if ($a['commentaire'] !== '') {
                foreach ($c->decouper('› ' . $a['commentaire'], $px - 6, false, TicketCanvas::W - TicketCanvas::MARGE - 110) as $n) {
                    $c->ecrire($n, 110, $c->y, $px - 6);
                    $c->y += (int)round(($px - 6) * 1.25);
                }
            }
            if ($i < $nb - 1) {
                $c->espace(5);
                $c->trait(1, true, 110);
                $c->espace(7);
            }
        }
    }

    private static function infos(TicketCanvas $c, array $d)
    {
        $c->deuxColonnes('Date : ' . $d['date'] . '  ' . self::heure($d['heure']), 'Caisse ' . $d['caisse'], 24);
        $c->deuxColonnes('Caissier : ' . $d['caissier'], $d['serveur'] !== '' ? 'Serveur : ' . $d['serveur'] : '', 24);
        $c->deuxColonnes($d['table'], $d['paiement'] !== '' ? 'Paiement : ' . $d['paiement'] : '', 24, true, false);
    }

    /** Ticket de vente remis au client. */
    public static function vente(array $d)
    {
        if (!self::ok()) {
            return null;
        }
        try {
            $c = new TicketCanvas();
            if ($d['duplicata'] !== '') {
                $c->bandeau($d['duplicata'], 28);
                $c->espace(8);
            }
            self::entete($c, $d);
            $c->trait(3);
            $c->espace(8);
            self::infos($c, $d);
            $c->espace(6);
            $c->bandeau('QTÉ    DÉSIGNATION', 22, 'g', 'MONTANT');
            $c->espace(10);
            self::articlesClient($c, $d['lignes'], true);
            $c->espace(10);
            $c->trait(3);
            $c->espace(12);
            $c->blocTotal('TOTAL', TicketModeles::montant($d['total']) . ' Ar', 34, 44);
            $c->espace(14);
            if ($d['biper'] !== '') {
                $c->cadreTexte('BEEPER  ' . $d['biper'], 46);
                $c->espace(14);
            }
            $c->trait(2, true);
            $c->espace(12);
            $c->ligneTexte('Merci de votre visite !', 32, true, 'c');
            $c->ligneTexte('À bientôt', 26, false, 'c');
            // Signature du développeur : toujours imprimée, indépendante des réglages et des données du ticket.
            $signature = \Pos\Core\Signature::ligne();
            if ($signature !== '') {
                $c->espace(8);
                $c->ligneTexte($signature, 20, false, 'c');
            }
            return $c->escpos();
        } catch (\Throwable $e) {
            error_log('[POS TICKET PRO] vente : ' . $e->getMessage());
            return null;
        }
    }

    /** Addition remise avant paiement. */
    public static function addition(array $d)
    {
        if (!self::ok()) {
            return null;
        }
        try {
            $c = new TicketCanvas();
            $c->paragraphe($d['entreprise'], 32, true, 'c', TicketCanvas::MARGE, null, 1.2);
            $c->espace(6);
            $c->bandeau('ADDITION', 54);
            $c->espace(12);
            $c->cadreTexte(mb_strtoupper($d['table'], 'UTF-8'), 62);
            $c->espace(10);
            $c->deuxColonnes('Ticket N° ' . $d['numero'], $d['date'] . '  ' . self::heure($d['heure']), 26, true, false);
            if ($d['serveur'] !== '' || $d['caissier'] !== '') {
                $c->deuxColonnes('Serveur : ' . ($d['serveur'] !== '' ? $d['serveur'] : $d['caissier']), $d['biper'] !== '' ? 'Beeper ' . $d['biper'] : '', 24, false, true);
            }
            $c->espace(6);
            $c->trait(3);
            $c->espace(10);
            self::articlesClient($c, $d['lignes'], true, 22);
            $c->espace(10);
            $c->trait(3);
            $c->espace(12);
            $c->blocTotal('À PAYER', TicketModeles::montant($d['total']) . ' Ar', 34, 46);
            $c->espace(16);
            $c->ligneTexte('Ce ticket n’est pas une facture.', 22, false, 'c');
            return $c->escpos();
        } catch (\Throwable $e) {
            error_log('[POS TICKET PRO] addition : ' . $e->getMessage());
            return null;
        }
    }

    /** Bon de préparation (cuisine, pizza, boisson, glace) : lisible de loin, sans prix. */
    public static function bon($titre, array $d)
    {
        if (!self::ok()) {
            return null;
        }
        try {
            $c = new TicketCanvas();
            $c->bandeau(mb_strtoupper($titre, 'UTF-8'), 66);
            $c->espace(12);
            $c->cadreTexte(mb_strtoupper($d['table'], 'UTF-8'), 56);
            $c->espace(12);
            $c->deuxColonnes('N° ' . $d['numero'], self::heure($d['heure']), 42, true);
            if ($d['biper'] !== '') {
                $c->espace(2);
                $c->cadreTexte('BEEPER  ' . $d['biper'], 40, 3);
            }
            $c->espace(8);
            $c->trait(4);
            $c->espace(12);
            $total = 0.0;
            $nb = count($d['lignes']);
            foreach ($d['lignes'] as $i => $a) {
                $total += (float)$a['qte'];
                $y0 = $c->y;
                $q = $a['qte'] . ' ×';
                $c->ecrire($q, 20, $y0, 22, true);
                foreach ($c->decouper($a['design'], 22, true, TicketCanvas::W - 100 - TicketCanvas::MARGE) as $k => $n) {
                    $c->ecrire($n, 100, $y0 + $k * 28, 22, true);
                }
                $lg = max(1, count($c->decouper($a['design'], 22, true, TicketCanvas::W - 100 - TicketCanvas::MARGE)));
                $c->y = $y0 + max(32, $lg * 28 + 6);
                if ($a['commentaire'] !== '') {
                    foreach ($c->decouper($a['commentaire'], 22, false, TicketCanvas::W - 124 - TicketCanvas::MARGE) as $n) {
                        $c->ecrire('›', 100, $c->y, 22, true);
                        $c->ecrire($n, 124, $c->y, 22);
                        $c->y += 28;
                    }
                }
                if ($i < $nb - 1) {
                    $c->espace(6);
                    $c->trait(1, true);
                    $c->espace(10);
                }
            }
            $c->espace(10);
            $c->trait(4);
            $c->espace(10);
            $c->deuxColonnes((int)$total . ' article' . ($total > 1 ? 's' : ''), $d['serveur'] !== '' ? 'Serveur : ' . $d['serveur'] : ($d['caissier'] !== '' ? $d['caissier'] : ''), 26, true, false);
            return $c->escpos();
        } catch (\Throwable $e) {
            error_log('[POS TICKET PRO] bon : ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Rapport de caisse (RAZ) : ventes par catégorie puis par article, modes de paiement, écart.
     * $r : entreprise, caissier, caisse, pv, date1, date2, categories [[nom, total, articles [[design, pu, qte, montant]]]],
     *      total_ventes, modes [[libelle, montant]], especes, billetage, ecart
     */
    public static function rapport(array $r)
    {
        if (!self::ok()) {
            return null;
        }
        try {
            $c = new TicketCanvas();
            $logo = $c->logo(self::chemin('photos/logo_facture.jpg'), TicketCanvas::MARGE, $c->y, 90);
            $titre = isset($r['titre']) ? $r['titre'] : 'RAPPORT DE CAISSE';
            $sous = isset($r['sous_titre']) ? $r['sous_titre'] : 'CLÔTURE (RAZ)';
            $c->ecrire($titre, TicketCanvas::W - TicketCanvas::MARGE - $c->largeurTexte($titre, 30, true), $c->y + 8, 30, true);
            $c->ecrire($sous, TicketCanvas::W - TicketCanvas::MARGE - $c->largeurTexte($sous, 26, false), $c->y + 48, 26);
            $c->y += ($logo ? $logo[1] : 80) + 8;
            $c->paragraphe($r['entreprise'], 32, true, 'c', TicketCanvas::MARGE, null, 1.2);
            $c->espace(6);
            $c->trait(3);
            $c->espace(8);
            $c->deuxColonnes('Caissier', (string)$r['caissier'], 26, false, true);
            $c->deuxColonnes('Caisse / Point de vente', $r['caisse'] . ' / ' . $r['pv'], 26, false, true);
            $c->deuxColonnes('Période', $r['date1'] === $r['date2'] ? $r['date1'] : $r['date1'] . ' au ' . $r['date2'], 26, false, true);
            $c->espace(8);
            $c->bandeau('VENTES PAR CATÉGORIE', 26);
            $c->espace(8);
            if (!$r['categories']) {
                $c->ligneTexte('Aucune vente sur cette période', 26, false, 'c');
            }
            foreach ($r['categories'] as $cat) {
                $c->espace(4);
                $c->ecrire(mb_strtoupper($cat['nom'], 'UTF-8'), TicketCanvas::MARGE, $c->y, 28, true);
                $m = self::nombre($cat['total']);
                $c->ecrire($m, TicketCanvas::W - TicketCanvas::MARGE - $c->largeurTexte($m, 28, true), $c->y, 28, true);
                $c->y += 36;
                $c->trait(2);
                $c->espace(5);
                foreach ($cat['articles'] as $a) {
                    $q = self::nombre($a['qte']) . ' ×';
                    $c->ecrire($q, 80 - $c->largeurTexte($q, 22, true), $c->y, 22, true);
                    $mt = self::nombre($a['montant']);
                    $wm = $c->largeurTexte($mt, 22, true);
                    $c->ecrire($mt, TicketCanvas::W - TicketCanvas::MARGE - $wm, $c->y, 22, true);
                    foreach ($c->decouper($a['design'], 22, false, TicketCanvas::W - TicketCanvas::MARGE - 92 - $wm - 10) as $n) {
                        $c->ecrire($n, 92, $c->y, 22);
                        $c->y += 28;
                    }
                }
                $c->espace(8);
            }
            $c->trait(3);
            $c->espace(10);
            $c->blocTotal('TOTAL VENTES', self::nombre($r['total_ventes']) . ' Ar', 28, 38);
            $c->espace(12);
            $c->bandeau('PAIEMENTS ET DÉDUCTIONS', 24);
            $c->espace(8);
            foreach ($r['modes'] as $m) {
                $c->deuxColonnes($m[0], self::nombre($m[1]), 26, false, true);
            }
            $c->espace(4);
            $c->trait(2, true);
            $c->espace(8);
            $c->deuxColonnes('Espèces encaissées', self::nombre($r['especes']), 28, true);
            $c->deuxColonnes('Billetage (comptage)', self::nombre($r['billetage']), 28, true);
            $c->espace(8);
            $c->blocTotal('ÉCART', self::nombre($r['ecart']), 32, 42);
            $c->espace(12);
            $c->ligneTexte('Imprimé le ' . date('d/m/Y à H:i'), 22, false, 'c');
            return $c->escpos();
        } catch (\Throwable $e) {
            error_log('[POS TICKET PRO] rapport : ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Récapitulatif de toutes les caisses : mêmes lignes que l'ancien ticket (famille, article, sous-total),
     * valeurs déjà formatées par la page, regroupées par catégorie.
     */
    public static function rapportToutesCaisses(array $r, array $lignes)
    {
        $cats = [];
        $cur = null;
        foreach ($lignes as $l) {
            $type = isset($l['type']) ? $l['type'] : 'article';
            if ($type === 'famille') {
                $cur = count($cats);
                $cats[] = ['nom' => (string)(isset($l['designation']) ? $l['designation'] : ''), 'total' => '', 'articles' => []];
            } elseif ($type === 'article' && $cur !== null) {
                $cats[$cur]['articles'][] = ['design' => (string)$l['designation'], 'pu' => isset($l['pu']) ? $l['pu'] : '',
                    'qte' => isset($l['qte']) ? $l['qte'] : '', 'montant' => isset($l['montant']) ? $l['montant'] : ''];
            } elseif ($type === 'soustotal' && $cur !== null) {
                $cats[$cur]['total'] = isset($l['montant']) ? $l['montant'] : '';
            }
        }
        $r['categories'] = $cats;
        $r['titre'] = 'TOUTES LES CAISSES';
        $r['sous_titre'] = 'RÉCAPITULATIF DES VENTES';
        return self::rapport($r);
    }
}
