<?php
namespace Pos\Services;

use Pos\Core\Config;
use Pos\Core\Database;

/**
 * Tickets dessinés dans l'éditeur (admin_tickets.php) et utilisés comme vrais tickets de l'application.
 *
 * L'éditeur enregistre, avec le modèle, un « rendu » : l'image du décor (tout ce qui est fixe : logo, cadres,
 * traits, textes) déjà en noir et blanc, plus la liste des textes à champs ({NUMERO}, {TOTAL}, {ARTICLES}…).
 * À l'impression, ce service reprend le décor, écrit les valeurs du vrai ticket aux bons endroits (la liste
 * des articles pousse le bas du ticket vers le bas) et renvoie les octets ESC/POS.
 * Si aucun modèle n'est affecté à l'emploi (ou si quoi que ce soit échoue), il renvoie null : l'appelant
 * garde alors le ticket d'origine.
 */
class TicketModeles
{
    const LARGEUR = 576;
    const EMPLOIS = [
        'facture'  => 'Ticket de vente',
        'addition' => 'Addition',
        'cuisine'  => 'Bon cuisine',
        'pizza'    => 'Bon pizza',
        'boisson'  => 'Bon boisson / glace',
    ];
    /** Champs proposés dans l'éditeur : code => libellé. */
    const CHAMPS = [
        'ENTREPRISE' => 'Nom de l’entreprise', 'VILLE' => 'Ville', 'ADRESSE' => 'Adresse', 'TELEPHONE' => 'Téléphone',
        'PV' => 'Point de vente', 'NUMERO' => 'Numéro du ticket', 'PIECE' => 'Numéro de pièce',
        'DATE' => 'Date', 'HEURE' => 'Heure', 'DATEHEURE' => 'Date et heure', 'CAISSE' => 'Caisse',
        'CAISSIER' => 'Caissier', 'SERVEUR' => 'Serveur', 'TABLE' => 'Table ou à emporter', 'BIPER' => 'Numéro du beeper',
        'PAIEMENT' => 'Mode de paiement', 'TOTAL' => 'Total à payer', 'NBARTICLES' => 'Nombre d’articles',
        'TITRE' => 'Nom du bon', 'DUPLICATA' => 'Mention duplicata', 'ARTICLES' => 'Liste des articles',
    ];
    /** Pixels de l'éditeur → points de GD (GD travaille à 96 points par pouce). */
    const PT = 0.75;

    private static $cache = [];

    /** Emploi d'un bon d'après son titre (CUISINE, PIZZA, GLACE, ADDITION…), ou '' si aucun modèle n'est possible. */
    public static function emploiDuBon($titre)
    {
        $t = strtoupper(trim((string)$titre));
        $alias = ['CUISINE' => 'cuisine', 'PLAT' => 'cuisine', 'PATISSERIE' => 'cuisine', 'PIZZA' => 'pizza',
            'BOISSON' => 'boisson', 'DESSERT_BOISSON' => 'boisson', 'JUS' => 'boisson', 'GLACE' => 'boisson', 'ADDITION' => 'addition'];
        return isset($alias[$t]) ? $alias[$t] : '';
    }

    public static function assurerTable()
    {
        $db = Database::getInstance();
        $db->execute("IF OBJECT_ID('dbo.ticket_emplois', 'U') IS NULL CREATE TABLE dbo.ticket_emplois ("
            . "emploi NVARCHAR(20) NOT NULL CONSTRAINT PK_pos_ticket_emplois PRIMARY KEY, modele_id INT NOT NULL)");
    }

    /** Modèle affecté à un emploi (tableau décodé) ou null. */
    public static function modelePour($emploi)
    {
        if (!isset(self::EMPLOIS[$emploi])) {
            return null;
        }
        if (array_key_exists($emploi, self::$cache)) {
            return self::$cache[$emploi];
        }
        $modele = null;
        try {
            $row = Database::getInstance()->queryOne(
                'SELECT m.contenu FROM dbo.ticket_emplois e JOIN dbo.ticket_modeles m ON m.id = e.modele_id WHERE e.emploi = ?', [$emploi]);
            if ($row && !empty($row['contenu'])) {
                $d = json_decode((string)$row['contenu'], true);
                if (is_array($d) && isset($d['rendu']['bits'], $d['rendu']['dyn'])) {
                    $modele = $d;
                }
            }
        } catch (\Throwable $e) {
            $modele = null;
        }
        return self::$cache[$emploi] = $modele;
    }

    /** Octets ESC/POS du ticket pour cet emploi, ou null pour garder le ticket d'origine. */
    public static function rendre($emploi, array $donnees)
    {
        $modele = self::modelePour($emploi);
        if ($modele === null) {
            return null;
        }
        try {
            $r = self::rendreModele($modele, $donnees);
            return $r === null ? null : self::escpos($r['bits'], $r['octetsParLigne'], $r['hauteur']);
        } catch (\Throwable $e) {
            error_log('[POS TICKET MODELE] ' . $emploi . ' : ' . $e->getMessage());
            return null;
        }
    }

    /** Raster ESC/POS « GS v 0 » par bandes de 256 lignes, puis coupe partielle. */
    public static function escpos($bits, $octetsParLigne, $hauteur, $copies = 1, $couper = true)
    {
        $sortie = "\x1B\x40\x1B\x61\x01";
        for ($c = 0; $c < $copies; $c++) {
            for ($y = 0; $y < $hauteur; $y += 256) {
                $h = min(256, $hauteur - $y);
                $sortie .= "\x1D\x76\x30\x00" . chr($octetsParLigne & 0xFF) . chr($octetsParLigne >> 8)
                    . chr($h & 0xFF) . chr($h >> 8) . substr($bits, $y * $octetsParLigne, $h * $octetsParLigne);
            }
            $sortie .= "\n\n\n\n";
            if ($couper) {
                $sortie .= "\x1D\x56\x41\x10";
            }
        }
        return $sortie;
    }

    // ------------------------------------------------------------------ Données du ticket

    public static function texteUtf8($s)
    {
        $s = (string)$s;
        if ($s !== '' && function_exists('mb_check_encoding') && !mb_check_encoding($s, 'UTF-8')) {
            $s = function_exists('iconv') ? (string)@iconv('CP1252', 'UTF-8//IGNORE', $s) : utf8_encode($s);
        }
        return trim($s);
    }

    private static function quantite($q)
    {
        $q = (float)$q;
        return (string)($q == (int)$q ? (int)$q : $q);
    }

    public static function montant($v)
    {
        return number_format((float)$v, 0, '', ' ');
    }

    /** Données du ticket d'après l'en-tête et les lignes de la commande (mêmes colonnes que la base). */
    public static function donneesCommande(array $entete, array $lignes, $titre = '', $prix = true)
    {
        $g = function ($cle, $defaut = '') use ($entete) {
            return isset($entete[$cle]) && $entete[$cle] !== null ? self::texteUtf8($entete[$cle]) : $defaut;
        };
        $numTable = $g('num_table', '0');
        $aEmporter = ($numTable === '' || $numTable === '0' || $g('type_vente') === 'vente_direct');
        $total = 0.0;
        $out = [];
        foreach ($lignes as $l) {
            $m = isset($l['montant']) ? (float)$l['montant'] : 0.0;
            $total += $m;
            $out[] = [
                'qte' => self::quantite(isset($l['quantite']) ? $l['quantite'] : 1),
                'design' => self::texteUtf8(isset($l['design_article']) ? $l['design_article'] : ''),
                'montant' => $m,
                'commentaire' => self::texteUtf8(isset($l['commentaire']) ? $l['commentaire'] : ''),
            ];
        }
        $totalEntete = isset($entete['montant_total']) ? (float)$entete['montant_total'] : 0.0;
        $d = self::donneesBase();
        $d = array_merge($d, [
            'pv' => $g('point_de_vente'),
            'numero' => $g('num_ticket') !== '' ? $g('num_ticket') : $g('num_piece'),
            'piece' => $g('num_piece'),
            'caisse' => $g('caisse'),
            'caissier' => $g('vendeur') !== '' ? $g('vendeur') : $g('caissier'),
            'serveur' => $g('serveur'),
            'table' => $aEmporter ? 'A emporter' : 'Table ' . $numTable,
            'biper' => ($g('biper') !== '' && $g('biper') !== '0') ? $g('biper') : '',
            'paiement' => $g('type_paiement'),
            'total' => $totalEntete > 0 ? $totalEntete : $total,
            'titre' => (string)$titre,
            'duplicata' => !empty($entete['is_duplicata']) ? 'DUPLICATA du ' . (!empty($entete['date_origine']) ? $entete['date_origine'] : date('d/m/Y')) : '',
            'lignes' => $out,
            'prix' => (bool)$prix,
        ]);
        if (!empty($entete['date_ticket'])) {
            $p = preg_split('/\s+/', trim((string)$entete['date_ticket']));
            $d['date'] = $p[0];
            $d['heure'] = isset($p[1]) ? $p[1] : $d['heure'];
        }
        return $d;
    }

    private static function donneesBase()
    {
        $d = ['entreprise' => '', 'ville' => '', 'adresse' => '', 'telephone' => '', 'date' => date('d/m/Y'), 'heure' => date('H:i:s')];
        try {
            $d['entreprise'] = Config::getInstance()->getNomEntreprise();
            $row = Database::getInstance()->queryOne('SELECT nom, ville, adresse, telephone FROM dbo.entreprise WHERE id = 1');
            if ($row) {
                foreach (['ville', 'adresse', 'telephone'] as $k) {
                    $d[$k] = self::texteUtf8(isset($row[$k]) ? $row[$k] : '');
                }
                if (!empty($row['nom'])) {
                    $d['entreprise'] = self::texteUtf8($row['nom']);
                }
            }
        } catch (\Throwable $e) {
        }
        return $d;
    }

    /** Ticket d'exemple, utilisé pour l'essai et l'aperçu dans l'éditeur. */
    public static function donneesExemple($emploi)
    {
        $d = self::donneesBase();
        return array_merge($d, [
            'pv' => '109', 'numero' => '1079', 'piece' => '402900649', 'caisse' => '2', 'caissier' => 'CAISSIER',
            'serveur' => 'SERVEUR', 'table' => $emploi === 'facture' ? 'A emporter' : 'Table 12', 'biper' => '7',
            'paiement' => 'Espèces', 'total' => 41000.0, 'titre' => strtoupper(self::EMPLOIS[$emploi] ?? ''), 'duplicata' => '',
            'prix' => in_array($emploi, ['facture', 'addition'], true),
            'lignes' => [
                ['qte' => '2', 'design' => 'Pizza Reine GM', 'montant' => 70000.0, 'commentaire' => 'bien cuite'],
                ['qte' => '1', 'design' => 'Coca Cola PM', 'montant' => 3500.0, 'commentaire' => ''],
                ['qte' => '3', 'design' => 'Tiramisu maison', 'montant' => 27000.0, 'commentaire' => ''],
            ],
        ]);
    }

    private static function valeurs(array $d)
    {
        $n = 0;
        foreach ($d['lignes'] as $l) {
            $n += (float)$l['qte'];
        }
        $get = function ($k) use ($d) {
            return isset($d[$k]) ? (string)$d[$k] : '';
        };
        return [
            'ENTREPRISE' => $get('entreprise'), 'VILLE' => $get('ville'), 'ADRESSE' => $get('adresse'), 'TELEPHONE' => $get('telephone'),
            'PV' => $get('pv'), 'NUMERO' => $get('numero'), 'PIECE' => $get('piece'), 'DATE' => $get('date'), 'HEURE' => $get('heure'),
            'DATEHEURE' => trim($get('date') . ' ' . $get('heure')), 'CAISSE' => $get('caisse'), 'CAISSIER' => $get('caissier'),
            'SERVEUR' => $get('serveur'), 'TABLE' => $get('table'), 'BIPER' => $get('biper'), 'PAIEMENT' => $get('paiement'),
            'TOTAL' => self::montant(isset($d['total']) ? $d['total'] : 0) . ' Ar', 'NBARTICLES' => (string)(int)$n,
            'TITRE' => $get('titre'), 'DUPLICATA' => $get('duplicata'),
        ];
    }

    // ------------------------------------------------------------------ Polices

    private static function dossierPolices()
    {
        $win = getenv('WINDIR') ?: 'C:/Windows';
        return rtrim(str_replace('\\', '/', $win), '/') . '/Fonts/';
    }

    /** Fichier de police pour une famille CSS de l'éditeur (Arial, 'Courier New'…). */
    public static function police($famille, $gras, $italique)
    {
        $f = strtolower(trim(str_replace(["'", '"'], '', (string)$famille)));
        // [normal, gras, italique, gras italique]
        $table = [
            'arial' => ['arial', 'arialbd', 'ariali', 'arialbi'], 'arial black' => ['ariblk', 'ariblk', 'ariblk', 'ariblk'],
            'verdana' => ['verdana', 'verdanab', 'verdanai', 'verdanaz'], 'tahoma' => ['tahoma', 'tahomabd', 'tahoma', 'tahomabd'],
            'trebuchet ms' => ['trebuc', 'trebucbd', 'trebucit', 'trebucbi'], 'georgia' => ['georgia', 'georgiab', 'georgiai', 'georgiaz'],
            'times new roman' => ['times', 'timesbd', 'timesi', 'timesbi'], 'courier new' => ['cour', 'courbd', 'couri', 'courbi'],
            'impact' => ['impact', 'impact', 'impact', 'impact'], 'comic sans ms' => ['comic', 'comicbd', 'comici', 'comicz'],
            'segoe script' => ['segoesc', 'segoescb', 'segoesc', 'segoescb'],
        ];
        $noms = isset($table[$f]) ? $table[$f] : $table['arial'];
        $i = ($gras ? 1 : 0) + ($italique ? 2 : 0);
        $candidats = [$noms[$i], $noms[$gras ? 1 : 0], $noms[0], 'arial'];
        foreach ($candidats as $nom) {
            foreach ([self::dossierPolices() . $nom . '.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans' . ($gras ? '-Bold' : '') . '.ttf'] as $chemin) {
                if (is_file($chemin)) {
                    return $chemin;
                }
            }
        }
        return null;
    }

    public static function largeur($texte, $police, $px)
    {
        if ($texte === '') {
            return 0;
        }
        $b = imagettfbbox($px * self::PT, 0, $police, $texte);
        return $b ? abs($b[2] - $b[0]) : 0;
    }

    /** Coupe un paragraphe en lignes qui tiennent dans $l points (même logique que l'éditeur). */
    public static function decouper($para, $police, $px, $l)
    {
        $lignes = [];
        $cur = '';
        foreach (preg_split('/(\s+)/u', $para, -1, PREG_SPLIT_DELIM_CAPTURE) as $m) {
            if ($m === '') {
                continue;
            }
            $essai = $cur . $m;
            if ($cur === '' || self::largeur($essai, $police, $px) <= $l) {
                $cur = $essai;
            } else {
                $lignes[] = rtrim($cur);
                $cur = ltrim($m);
            }
            while (mb_strlen($cur, 'UTF-8') > 1 && self::largeur($cur, $police, $px) > $l) {
                $i = mb_strlen($cur, 'UTF-8') - 1;
                while ($i > 1 && self::largeur(mb_substr($cur, 0, $i, 'UTF-8'), $police, $px) > $l) {
                    $i--;
                }
                $lignes[] = mb_substr($cur, 0, $i, 'UTF-8');
                $cur = mb_substr($cur, $i, null, 'UTF-8');
            }
        }
        $lignes[] = $cur;
        return $lignes;
    }

    /** Lignes d'un texte à champs : chaque élément est une chaîne, ou [gauche, droite] pour une ligne d'article. */
    private static function lignesObjet(array $o, array $d, array $vals, $police)
    {
        $px = (float)$o['taille'];
        $l = (float)$o['l'];
        $texte = isset($o['texte']) ? (string)$o['texte'] : '';
        if (isset($o['type']) && $o['type'] === 'champ') {
            $f = isset($o['format']) ? $o['format'] : '';
            $texte = $f === 'date' ? '{DATE}' : ($f === 'heure' ? '{HEURE}' : '{DATEHEURE}');
        }
        $lignes = [];
        foreach (explode("\n", $texte) as $para) {
            if (strpos($para, '{ARTICLES}') !== false) {
                foreach ($d['lignes'] as $a) {
                    $gauche = $a['qte'] . ' x ' . $a['design'];
                    $droite = !empty($d['prix']) ? self::montant($a['montant']) : '';
                    $reste = $l - ($droite !== '' ? self::largeur($droite, $police, $px) + 16 : 0);
                    $morceaux = self::decouper($gauche, $police, $px, max(40, $reste));
                    foreach ($morceaux as $i => $m) {
                        $lignes[] = [$m, $i === 0 ? $droite : ''];
                    }
                    if ($a['commentaire'] !== '') {
                        foreach (self::decouper('   > ' . $a['commentaire'], $police, $px, $l) as $m) {
                            $lignes[] = [$m, ''];
                        }
                    }
                }
                continue;
            }
            $para = preg_replace_callback('/\{([A-Z]+)\}/', function ($m) use ($vals) {
                return isset($vals[$m[1]]) ? $vals[$m[1]] : '';
            }, $para);
            // {>} : ce qui suit est aligné au bord droit (prix, total…), sur la même ligne.
            if (strpos($para, '{>}') !== false) {
                $p = explode('{>}', $para, 2);
                $lignes[] = [trim($p[0]), trim($p[1])];
                continue;
            }
            foreach (self::decouper($para, $police, $px, $l) as $m) {
                $lignes[] = $m;
            }
        }
        return $lignes;
    }

    // ------------------------------------------------------------------ Rendu

    /**
     * @return array|null ['bits' => octets, 'octetsParLigne' => int, 'hauteur' => int, 'image' => GdImage]
     */
    public static function rendreModele(array $modele, array $donnees)
    {
        if (!function_exists('imagettftext')) {
            return null;
        }
        $r = $modele['rendu'];
        $bpl = (int)ceil(self::LARGEUR / 8);
        $h0 = (int)$r['h'];
        $fixe = base64_decode((string)$r['bits'], true);
        if ($fixe === false || $h0 < 1 || strlen($fixe) !== $bpl * $h0) {
            return null;
        }
        $vals = self::valeurs($donnees);
        // 1. Mise en page de chaque texte à champs : lignes et hauteur réelle.
        $dyn = [];
        foreach ($r['dyn'] as $o) {
            $o = array_merge(['gras' => false, 'italique' => false, 'souligne' => false, 'align' => 'left', 'interligne' => 1.2,
                'inverse' => false, 'police' => 'Arial', 'type' => 'texte', 'texte' => ''], $o);
            $font = self::police($o['police'], !empty($o['gras']), !empty($o['italique']));
            if ($font === null) {
                return null;
            }
            $lignes = self::lignesObjet($o, $donnees, $vals, $font);
            $lh = $o['taille'] * $o['interligne'];
            $h = (int)round(count($lignes) * $lh + (!empty($o['inverse']) ? $o['taille'] * 0.3 : 0));
            $liste = strpos((string)$o['texte'], '{ARTICLES}') !== false;
            $dyn[] = ['o' => $o, 'font' => $font, 'lignes' => $lignes, 'lh' => $lh, 'h' => max(1, $h), 'liste' => $liste];
        }
        usort($dyn, function ($a, $b) {
            return $a['o']['y'] <=> $b['o']['y'];
        });
        // 2. Zones qui changent de hauteur : tout ce qui est dessous est décalé.
        $zones = [];
        $finPrec = -1;
        foreach ($dyn as $i => $e) {
            $y = (int)round($e['o']['y']);
            $hd = (int)round($e['o']['h']);
            $nouv = $e['liste'] ? $e['h'] : max($hd, $e['h']);
            if ($y >= $finPrec && $nouv !== $hd) {
                $zones[] = ['y' => $y, 'h' => $hd, 'n' => $nouv];
                $finPrec = $y + $hd;
            }
        }
        $lignesSource = [];
        $dest = [];      // y source de zone => y destination
        $cur = 0;
        foreach ($zones as $z) {
            $finZone = min($h0, $z['y'] + $z['h']);
            $garde = ($z['n'] < $z['h']) ? $z['y'] + $z['n'] : $finZone;
            for ($y = $cur; $y < $garde && $y < $h0; $y++) {
                if ($y === $z['y']) {
                    $dest[$z['y']] = count($lignesSource);
                }
                $lignesSource[] = $y;
            }
            if (!isset($dest[$z['y']])) {
                $dest[$z['y']] = count($lignesSource);
            }
            for ($k = $z['h']; $k < $z['n']; $k++) {
                $lignesSource[] = -1;
            }
            $cur = $finZone;
        }
        for ($y = $cur; $y < $h0; $y++) {
            $lignesSource[] = $y;
        }
        $hauteur = max(1, count($lignesSource));
        $decalage = function ($y) use ($zones) {
            $s = 0;
            foreach ($zones as $z) {
                if ($z['y'] + $z['h'] <= $y) {
                    $s += $z['n'] - $z['h'];
                }
            }
            return $s;
        };
        // 3. Décor.
        $img = imagecreatetruecolor(self::LARGEUR, $hauteur);
        $blanc = imagecolorallocate($img, 255, 255, 255);
        $noir = imagecolorallocate($img, 0, 0, 0);
        imagefilledrectangle($img, 0, 0, self::LARGEUR, $hauteur, $blanc);
        foreach ($lignesSource as $yd => $ys) {
            if ($ys < 0) {
                continue;
            }
            $base = $ys * $bpl;
            for ($b = 0; $b < $bpl; $b++) {
                $v = ord($fixe[$base + $b]);
                if ($v === 0) {
                    continue;
                }
                for ($k = 0; $k < 8; $k++) {
                    if ($v & (0x80 >> $k)) {
                        imagesetpixel($img, $b * 8 + $k, $yd, $noir);
                    }
                }
            }
        }
        // 4. Textes à champs.
        foreach ($dyn as $e) {
            $o = $e['o'];
            $y0 = (int)round($o['y']);
            $yd = isset($dest[$y0]) ? $dest[$y0] : $y0 + $decalage($y0);
            $x0 = (float)$o['x'];
            $l = (float)$o['l'];
            $px = (float)$o['taille'];
            $inverse = !empty($o['inverse']);
            if ($inverse) {
                imagefilledrectangle($img, (int)$x0, $yd, (int)($x0 + $l), $yd + $e['h'], $noir);
            }
            $couleur = $inverse ? $blanc : $noir;
            $decale = $inverse ? $px * 0.15 : 0;
            foreach ($e['lignes'] as $i => $ligne) {
                $ty = $yd + $decale + $i * $e['lh'] + ($e['lh'] - $px) / 2 + $px * 0.82;
                $gauche = is_array($ligne) ? $ligne[0] : $ligne;
                $droite = is_array($ligne) ? $ligne[1] : '';
                $w = self::largeur($gauche, $e['font'], $px);
                $tx = $o['align'] === 'center' && !is_array($ligne) ? $x0 + ($l - $w) / 2 : ($o['align'] === 'right' && !is_array($ligne) ? $x0 + $l - $w : $x0);
                if ($gauche !== '') {
                    imagettftext($img, $px * self::PT, 0, (int)round($tx), (int)round($ty), $couleur, $e['font'], $gauche);
                    if (!empty($o['souligne'])) {
                        imagefilledrectangle($img, (int)$tx, (int)($ty + max(1, $px * 0.08)), (int)($tx + $w), (int)($ty + max(1, $px * 0.08) + max(1, round($px / 14)) - 1), $couleur);
                    }
                }
                if ($droite !== '') {
                    $wd = self::largeur($droite, $e['font'], $px);
                    imagettftext($img, $px * self::PT, 0, (int)round($x0 + $l - $wd), (int)round($ty), $couleur, $e['font'], $droite);
                }
            }
        }
        // 5. Noir et blanc pur (même seuil que l'éditeur), 1 bit par point.
        $bits = str_repeat("\0", $bpl * $hauteur);
        for ($y = 0; $y < $hauteur; $y++) {
            for ($x = 0; $x < self::LARGEUR; $x++) {
                if ((imagecolorat($img, $x, $y) & 0xFF) < 140) {
                    $i = $y * $bpl + ($x >> 3);
                    $bits[$i] = chr(ord($bits[$i]) | (0x80 >> ($x & 7)));
                }
            }
        }
        return ['bits' => $bits, 'octetsParLigne' => $bpl, 'hauteur' => $hauteur, 'image' => $img];
    }
}
