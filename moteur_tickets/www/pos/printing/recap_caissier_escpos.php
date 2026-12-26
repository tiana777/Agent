<?php require_once dirname(dirname(dirname(__DIR__))) . '/src/Autoloader.php'; \Pos\Security\PageGuard::requireLogin('../pages/login.php'); ?>
<?php
/**
 * Ticket récapitulatif caissier en ESC/POS (imprimante thermique 80 mm), sans Word.
 * Les requêtes et la formule de calcul reprennent celles de la page RAZ par caissier,
 * pour que le ticket imprimé affiche les mêmes chiffres que l'écran.
 *
 * recap_caissier_octets()  : construit les octets ESC/POS (sans rien imprimer).
 * recap_caissier_imprimer(): dépose le ticket dans raw_queue (lu par cashprinter_watcher.ps1).
 */

if (!function_exists('recap_montant')) {
    function recap_montant($m)
    {
        return number_format((float)$m, 0, ',', ' ');
    }
}

if (!function_exists('recap_ascii')) {
    /* Texte imprimable sur toute imprimante : accents remplac�s par la lettre simple. */
    function recap_ascii($s)
    {
        $map = [
            "é"=>"e","è"=>"e","ê"=>"e","ë"=>"e","É"=>"E","È"=>"E","Ê"=>"E","Ë"=>"E",
            "à"=>"a","â"=>"a","ä"=>"a","À"=>"A","Â"=>"A","Ä"=>"A",
            "ç"=>"c","Ç"=>"C","î"=>"i","ï"=>"i","Î"=>"I","Ï"=>"I",
            "ô"=>"o","ö"=>"o","Ô"=>"O","Ö"=>"O",
            "ù"=>"u","û"=>"u","ü"=>"u","Ù"=>"U","Û"=>"U","Ü"=>"U",
            "œ"=>"oe","Œ"=>"OE","æ"=>"ae","’"=>"'","‘"=>"'","–"=>"-","—"=>"-","€"=>"EUR","°"=>"o"
        ];
        $s = strtr((string)$s, $map);
        return preg_replace('/[^ -~]/', '', $s);
    }
}

if (!function_exists('recap_ligne')) {
    /* Ligne sur 42 caractères : texte à gauche, valeur à droite. */
    function recap_ligne($gauche, $droite, $largeur = 42)
    {
        $gauche = recap_ascii($gauche);
        $droite = recap_ascii($droite);
        $max = $largeur - strlen($droite) - 1;
        if (strlen($gauche) > $max) {
            $gauche = substr($gauche, 0, max(1, $max));
        }
        $espaces = str_repeat(' ', max(1, $largeur - strlen($gauche) - strlen($droite)));
        return $gauche . $espaces . $droite . "\n";
    }
}

if (!function_exists('recap_valeur')) {
    function recap_valeur($ligne, $cle)
    {
        return (is_array($ligne) && isset($ligne[$cle]) && $ligne[$cle] !== null) ? (float)$ligne[$cle] : 0.0;
    }
}

if (!function_exists('recap_scalaire')) {
    /* Première valeur d'une requête SUM(...) : 0 si aucune ligne. */
    function recap_scalaire($conn, $sql, $cle = 'total_montant')
    {
        $st = sqlsrv_query($conn, $sql);
        if ($st === false) {
            error_log('[POS PRINT] ' . print_r(sqlsrv_errors(), true));
            return 0.0;
        }
        $row = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC);
        return recap_valeur($row, $cle);
    }
}

if (!function_exists('recap_caissier_octets')) {
    function recap_caissier_octets($conn, $caisse, $point_de_vente, $nom_caisse, $date1, $date2)
    {
        $pv  = str_replace("'", "''", (string)$point_de_vente);
        $nom = str_replace("'", "''", (string)$nom_caisse);
        // Sessions couvertes par la RAZ demandée (id_farany), sinon celles pas encore billetées de la caisse.
        $idRaz = isset($_GET['id_farany']) ? $_GET['id_farany'] : 0;
        // Sans numero de billetage : caisse deja billetee pour ce caissier -> on imprime son dernier billetage (sinon le ticket sortirait vide).
        if (!ctype_digit((string)$idRaz) || (int)$idRaz === 0) {
            if (\Pos\Services\JourComptable::etatCloture($point_de_vente, $caisse, 0, 'caissier', $nom_caisse) === 'cloture') {
                $idRaz = \Pos\Services\JourComptable::dernierBilletage($point_de_vente, $caisse, 'caissier', $nom_caisse);
            }
        }
        $condSessions = \Pos\Services\JourComptable::conditionSessions($point_de_vente, $caisse, $idRaz, 'caissier', $nom_caisse);

        // Filtre commun : ventes des sessions couvertes par la RAZ, du caissier, du point de vente.
        $base = "FROM commande_lignes L
            INNER JOIN commandes E ON E.num_piece=L.num_piece
            LEFT JOIN F_ARTICLE A ON A.AR_Ref=L.ref_article
            LEFT JOIN F_CATALOGUE C ON C.CL_No=A.CL_No1
            WHERE E.session_id IN (SELECT s.id FROM sessions_utilisateurs s WHERE " . $condSessions . ")
            AND E.etat=1 AND E.point_de_vente='" . $pv . "' AND E.vendeur='" . $nom . "'";

        // 1) Produits vendus (même regroupement que la RAZ)
        $produits = [];
        $st = sqlsrv_query($conn, "SELECT C.CL_Intitule AS categorie, L.ref_article, L.design_article, MAX(L.Pu) AS pu, SUM(L.quantite) AS qte, SUM(" . \Pos\Services\OffertPolicy::montantLigneSql('L') . ") AS montant " . $base . " GROUP BY C.CL_Intitule, L.ref_article, L.design_article ORDER BY montant DESC");
        if ($st !== false) {
            while ($r = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)) { $produits[] = $r; }
        }
        $total_ventes = 0.0;
        foreach ($produits as $p) { $total_ventes += (float)$p['montant']; }

        // 2) Modes de paiement (mêmes conditions que la page RAZ)
        $espece  = recap_scalaire($conn, "SELECT SUM(L.montant) AS total_montant " . $base . " AND E.type_paiement='espece' ", 'total_montant');
        $mvola   = recap_scalaire($conn, "SELECT SUM(L.montant) AS total_montant " . $base . " AND L.montant<>'0' AND E.type_paiement='Mvola' ");
        $airtel  = recap_scalaire($conn, "SELECT SUM(L.montant) AS total_montant " . $base . " AND L.montant<>'0' AND E.type_paiement LIKE '%Airtel%' ");
        $orange  = recap_scalaire($conn, "SELECT SUM(L.montant) AS total_montant " . $base . " AND L.montant<>'0' AND E.type_paiement LIKE '%Orange%' ");
        $cheque  = recap_scalaire($conn, "SELECT SUM(L.montant) AS total_montant " . $base . " AND L.montant<>'0' AND E.type_paiement LIKE '%Cheque%' ");
        $tpe     = recap_scalaire($conn, "SELECT SUM(L.montant) AS total_montant " . $base . " AND L.montant<>'0' AND E.type_paiement LIKE '%TPE%' ");
        $billet  = recap_scalaire($conn, "SELECT SUM(L.montant) AS total_montant " . $base . " AND L.montant<>'0' AND E.type_paiement LIKE '%billet%' AND L.offert<>1 AND L.offert<>3");
        $offert50  = recap_scalaire($conn, "SELECT SUM(A.montant_offert) AS montant_offert FROM (SELECT SUM(L.quantite*L.Pu) AS montant_offert " . $base . " AND L.offert=1 AND L.montant<>0 GROUP BY L.montant) A", 'montant_offert');
        $offert100 = recap_scalaire($conn, "SELECT SUM(A.montant_offert) AS montant_offert FROM (SELECT SUM(L.quantite*L.Pu) AS montant_offert " . $base . " AND L.offert=1 AND L.montant=0 GROUP BY L.montant) A", 'montant_offert');

        // 3) Billetage du caissier pour le jour
        $billetage = 0.0;
        $stb = sqlsrv_query($conn, "SELECT TOP 1 Total FROM billetage WHERE vendeur='" . $nom . "' AND portee='caissier' AND " . (ctype_digit((string)$idRaz) && (int)$idRaz > 0 ? "id = " . (int)$idRaz : "1=1") . " ORDER BY date_save DESC");
        if ($stb !== false) {
            $rb = sqlsrv_fetch_array($stb, SQLSRV_FETCH_ASSOC);
            $billetage = recap_valeur($rb, 'Total');
        }

        // 4) Formule identique à la page RAZ
        $offert = $offert50 / 2;
        $net_caisse = $total_ventes - ($billet + $tpe + $cheque + $orange + $airtel + $mvola);
        $ecart = $billetage - $net_caisse;

        // 5) Mise en page par defaut : image, ventes par categorie puis par article. Le ticket texte ci-dessous sert de secours.
        $categories = [];
        foreach ($produits as $p) {
            $nomCat = \Pos\Services\TicketModeles::texteUtf8(isset($p['categorie']) ? $p['categorie'] : '') ?: 'Autres';
            if (!isset($categories[$nomCat])) {
                $categories[$nomCat] = ['nom' => $nomCat, 'total' => 0.0, 'articles' => []];
            }
            $categories[$nomCat]['total'] += (float)$p['montant'];
            $categories[$nomCat]['articles'][] = ['design' => \Pos\Services\TicketModeles::texteUtf8($p['design_article']), 'pu' => (float)$p['pu'],
                'qte' => (float)$p['qte'], 'montant' => (float)$p['montant']];
        }
        uasort($categories, function ($a, $b) {
            return $b['total'] <=> $a['total'];
        });
        $pro = \Pos\Services\TicketsPro::rapport([
            'entreprise' => \Pos\Core\Config::getInstance()->getNomEntreprise(), 'caissier' => (string)$nom_caisse, 'caisse' => (string)$caisse,
            'pv' => (string)$point_de_vente, 'date1' => (string)$date1, 'date2' => (string)$date2, 'categories' => array_values($categories),
            'total_ventes' => $total_ventes,
            'modes' => [['Mvola', $mvola], ['Airtel Money', $airtel], ['Orange Money', $orange], ['Cheque', $cheque], ['TPE / Carte', $tpe],
                ['En compte', $billet], ['Offert 50 %', $offert], ['Offert 100 %', $offert100]],
            'especes' => $net_caisse, 'billetage' => $billetage, 'ecart' => $ecart,
        ]);
        if ($pro !== null) {
            return $pro;
        }

        // 5 bis) Mise en page ESC/POS texte (secours)
        $t = "\x1B\x40";                       // init
        $t .= "\x1B\x61\x01";                  // centré
        $t .= "\x1B\x45\x01\x1D\x21\x11" . \Pos\Core\Config::getInstance()->getNomEntreprise() . "\n" . "\x1D\x21\x00\x1B\x45\x00";
        $t .= "RAPPORT CAISSIER\n";
        $t .= "\x1B\x61\x00";                  // gauche
        $t .= str_repeat('=', 42) . "\n";
        $t .= recap_ligne('Caissier :', (string)$nom_caisse);
        $t .= recap_ligne('Caisse / PV :', $caisse . ' / ' . $point_de_vente);
        $t .= recap_ligne('Periode :', $date1 . ' au ' . $date2);
        $t .= str_repeat('-', 42) . "\n";
        $t .= "\x1B\x45\x01" . recap_ligne('DESIGNATION', 'MONTANT') . "\x1B\x45\x00";
        $t .= str_repeat('-', 42) . "\n";
        foreach ($produits as $p) {
            $t .= recap_ligne(trim(pos_utf8_encode((string)$p['design_article'])), '');
            $t .= recap_ligne('  ' . recap_montant($p['pu']) . ' x ' . recap_montant($p['qte']), recap_montant($p['montant']));
        }
        if (count($produits) === 0) {
            $t .= "Aucune vente sur cette periode\n";
        }
        $t .= str_repeat('-', 42) . "\n";
        $t .= "\x1B\x45\x01" . recap_ligne('TOTAL VENTES', recap_montant($total_ventes)) . "\x1B\x45\x00";
        $t .= str_repeat('-', 42) . "\n";
        $t .= recap_ligne('Mvola', recap_montant($mvola));
        $t .= recap_ligne('Airtel', recap_montant($airtel));
        $t .= recap_ligne('Orange', recap_montant($orange));
        $t .= recap_ligne('Cheque', recap_montant($cheque));
        $t .= recap_ligne('TPE', recap_montant($tpe));
        $t .= recap_ligne('En compte', recap_montant($billet));
        $t .= recap_ligne('Offert 50%', recap_montant($offert));
        $t .= recap_ligne('Offert 100%', recap_montant($offert100));
        $t .= str_repeat('-', 42) . "\n";
        $t .= recap_ligne('Especes encaissees', recap_montant($net_caisse));
        $t .= recap_ligne('Billetage especes', recap_montant($billetage));
        $t .= "\x1B\x45\x01\x1D\x21\x01" . recap_ligne('ECART', recap_montant($ecart)) . "\x1D\x21\x00\x1B\x45\x00";
        $t .= str_repeat('=', 42) . "\n";
        $t .= "\x1B\x61\x01" . "Imprime le " . date('d/m/Y H:i') . "\n";
        $t .= "\n\n\n\n";
        $t .= "\x1D\x56\x41\x10";              // coupe partielle

        return $t;
    }
}

if (!function_exists('recap_caissier_imprimer')) {
    /** Dépose le ticket dans la file d'impression caisse. Retourne true si le fichier est écrit. */
    function recap_caissier_imprimer($conn, $caisse, $point_de_vente, $nom_caisse, $date1, $date2)
    {
        $octets = recap_caissier_octets($conn, $caisse, $point_de_vente, $nom_caisse, $date1, $date2);
        // Même file et même écriture atomique que les tickets de vente, sur l'imprimante de caisse.
        $imprimante = new \Pos\Services\ThermalPrinter(\Pos\Core\Config::getInstance()->getPrinter('cash'));
        return $imprimante->printRaw($octets);
    }
}
