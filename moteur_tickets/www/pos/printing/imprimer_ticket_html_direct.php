<?php
if (!function_exists('imprimer_ticket_vente_direct')) {
    function format_ligne_escpos($left, $right, $width = 42) {
        $leftLen = strlen($left);
        $rightLen = strlen($right);
        if ($leftLen + $rightLen > $width) {
            $left = substr($left, 0, max(1, $width - $rightLen - 1)) . ' ';
            $leftLen = strlen($left);
        }
        $spaces = str_repeat(' ', max(1, $width - $leftLen - $rightLen));
        return $left . $spaces . $right . "\n";
    }
    function imprimer_ticket_vente_direct($conn, $num_piece, $type_impression = 'FACTURE', $categorie_filtre = '') {
        if (!$conn || empty($num_piece)) {
            return false;
        }
        $config = \Pos\Core\Config::getInstance();
        $sql_e = "SELECT TOP 1 * FROM commandes WHERE num_piece = ?";
        $stmt_e = sqlsrv_query($conn, $sql_e, [$num_piece]);
        if ($stmt_e === false || !($entete = sqlsrv_fetch_array($stmt_e, SQLSRV_FETCH_ASSOC))) {
            return false;
        }
        $sql_l = "SELECT * FROM commande_lignes WHERE num_piece = ? AND offert <> 3";
        $stmt_l = sqlsrv_query($conn, $sql_l, [$num_piece]);
        $lignes = [];
        $total_calcul = 0;
        if ($stmt_l !== false) {
            while ($row = sqlsrv_fetch_array($stmt_l, SQLSRV_FETCH_ASSOC)) {
                $lignes[] = $row;
                $total_calcul += (float)$row['montant'];
            }
        }
        $point_de_vente = !empty($entete['point_de_vente']) ? trim($entete['point_de_vente']) : 'ANALAKELY';
        $caisse_raw     = !empty($entete['caisse']) ? trim((string)$entete['caisse']) : '01';
        $caisse_fmt     = (ctype_digit($caisse_raw) && strlen($caisse_raw) == 1) ? '0' . $caisse_raw : $caisse_raw;
        $vendeur        = !empty($entete['vendeur']) ? trim($entete['vendeur']) : 'CAISSIER';
        $serveur        = !empty($entete['serveur']) ? trim($entete['serveur']) : '';
        $num_ticket     = !empty($entete['num_ticket']) ? trim($entete['num_ticket']) : '---';
        $num_table      = !empty($entete['num_table']) ? trim($entete['num_table']) : '0';
        $biper          = !empty($entete['biper']) ? trim($entete['biper']) : '';
        $type_vente     = !empty($entete['type_vente']) ? trim($entete['type_vente']) : 'vente_direct';
        $type_paiement  = !empty($entete['type_paiement']) ? trim($entete['type_paiement']) : 'Espece';
        $montant_total  = $total_calcul > 0 ? $total_calcul : (float)$entete['montant_total'];
        $date_str       = date("d/m/Y");
        $heure_str      = date("H:i:s");
        $date_heure     = $date_str . ' ' . $heure_str;
        $titre_document = ($type_impression === 'RECAP')
            ? 'RÉCAPITULATION DES VENTES TOUTES CAISSES'
            : 'FACTURE / TICKET DE VENTE';
        $html = '<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Ticket ' . htmlspecialchars($num_ticket) . '</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        body { background: #eef2f5; margin: 20px; font-family: Arial, Helvetica, sans-serif; display: flex; justify-content: center; }
        .ticket-wrapper { background: #fff; width: 80mm; padding: 4mm 4mm 8mm 4mm; box-sizing: border-box; box-shadow: 0 4px 15px rgba(0,0,0,.15); }
        .ticket-content { width: 72mm; margin: 0 auto; color: #000; font-size: 8.5pt; line-height: 1.25; }
        .center { text-align: center; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .title-main { font-size: 14.5pt; font-weight: 900; letter-spacing: .3px; margin-bottom: 3px; text-transform: uppercase; }
        .title-sub { font-size: 9.5pt; font-weight: bold; margin: 2px 0 4px; text-transform: uppercase; line-height: 1.2; }
        .title-date { font-size: 8.5pt; font-weight: 600; margin-bottom: 6px; }
        .divider-dashed { border-top: 1px dashed #000; margin: 6px 0; }
        .divider { border-top: 1px solid #000; margin: 6px 0; }
        .meta-block { display: flex; justify-content: space-between; align-items: flex-start; gap: 6px; margin-top: 4px; }
        .logo-box { width: 34mm; flex-shrink: 0; }
        .logo { display: block; width: 100%; max-height: 24mm; object-fit: contain; }
        .meta-right { flex: 1; text-align: right; font-size: 8.5pt; line-height: 1.35; }
        .meta-caisse { font-size: 10pt; font-weight: bold; margin-top: 2px; }
        .pv-caissier { margin-top: 6px; font-size: 8.5pt; line-height: 1.35; }
        .pv-caissier .lbl { font-weight: bold; }
        .pv-caissier .val { display: block; margin-bottom: 2px; }
        .sub-info-row { margin: 4px 0; text-align: center; }
        .ticket-number { display: block; font-size: 20pt; font-weight: bold; line-height: 1.1; }
        .piece-number { display: block; font-size: 8pt; margin-top: 2px; }
        .table-articles { width: 100%; border-collapse: collapse; font-size: 8pt; margin-top: 4px; }
        .table-articles th { font-weight: bold; padding: 4px 0; border-top: 1px solid #000; border-bottom: 1px solid #000; }
        .table-articles td { padding: 3px 0; vertical-align: top; }
        .col-desig { width: 46%; text-align: left; }
        .col-pu { width: 18%; text-align: right; }
        .col-qte { width: 10%; text-align: center; }
        .col-mnt { width: 26%; text-align: right; }
        .total-general-row { border-top: 2px solid #000; border-bottom: 2px solid #000; }
        .total-general-row td { padding: 5px 0 !important; font-size: 9.5pt; }
        .section-reglements { margin-top: 8px; width: 100%; font-size: 8pt; }
        .reglement-header { font-weight: bold; font-size: 8.5pt; border-bottom: 1px solid #000; padding-bottom: 3px; margin-bottom: 4px; }
        .table-reglements { width: 100%; border-collapse: collapse; font-size: 8pt; }
        .table-reglements td { padding: 2px 0; }
        .reglement-label { width: 62%; text-align: left; }
        .reglement-valeur { width: 38%; text-align: right; }
        .ligne-total-reglement { border-top: 1px dashed #444; font-weight: bold; }
        .ligne-ecart { border-top: 1.5px solid #000; border-bottom: 1.5px solid #000; font-weight: bold; }
        .ligne-ecart td { padding: 4px 0; font-size: 8.5pt; }
        @media print {
            body { background: #fff; margin: 0; padding: 0; display: block; }
            .ticket-wrapper { box-shadow: none; padding: 0; margin: 0; width: 80mm; }
        }
    </style>
</head>
<body>
<div class="ticket-wrapper">
  <div class="ticket-content">
    <div class="center">
      <div class="title-main">' . htmlspecialchars(\Pos\Core\Config::getInstance()->getNomEntreprise(), ENT_QUOTES, 'UTF-8') . '</div>
      <div class="title-sub">' . htmlspecialchars($titre_document) . '</div>
      <div class="title-date">du ' . $date_str . ' &agrave; ' . $date_str . '</div>
    </div>
    <div class="divider-dashed"></div>
    <div class="meta-block">
      <div class="logo-box">
        <img class="logo" src="../photos/logo_facture.jpg" alt="Mon entreprise" onerror="this.onerror=null;this.src=\'../photos/new-logo.png\';">
      </div>
      <div class="meta-right">
        <div><b>Date :</b> ' . $date_str . '</div>
        <div><b>Heure :</b> ' . $heure_str . '</div>
        <div class="meta-caisse">Caisse ' . htmlspecialchars($caisse_fmt) . '</div>
      </div>
    </div>
    <div class="pv-caissier">
      <span class="lbl">Point de vente :</span>
      <span class="val">' . htmlspecialchars($point_de_vente) . '</span>
      <span class="lbl">Caissier :</span>
      <span class="val">' . htmlspecialchars($vendeur) . '</span>
    </div>
    <div class="sub-info-row">
      <span class="ticket-number">Ticket N&deg; : ' . htmlspecialchars($num_ticket) . '</span>
      <span class="piece-number"><b>Pi&egrave;ce :</b> ' . htmlspecialchars($num_piece) . '</span>
    </div>
    <table class="table-articles">
      <thead>
        <tr>
          <th class="col-desig">D&eacute;signation</th>
          <th class="col-pu">P.U</th>
          <th class="col-qte">Qt&eacute;</th>
          <th class="col-mnt">Montant</th>
        </tr>
      </thead>
      <tbody>';
        foreach ($lignes as $l) {
            $design = htmlspecialchars($l['design_article']);
            $qte    = (int)$l['quantite'];
            $pu     = number_format((float)$l['Pu'], 0, ',', ' ');
            $mnt    = number_format((float)$l['montant'], 0, ',', ' ');
            $html .= '<tr>
                <td class="col-desig">' . $design . '</td>
                <td class="col-pu">' . $pu . '</td>
                <td class="col-qte">' . $qte . '</td>
                <td class="col-mnt">' . $mnt . '</td>
            </tr>';
        }
        $html .= '<tr class="total-general-row">
          <td colspan="2" class="bold">TOTAL G&Eacute;N&Eacute;RAL</td>
          <td class="col-qte bold">' . count($lignes) . '</td>
          <td class="col-mnt bold">' . number_format($montant_total, 0, ',', ' ') . '</td>
        </tr>
      </tbody>
    </table>
    <div class="section-reglements">
      <div class="reglement-header">D&Eacute;TAIL DU R&Egrave;GLEMENT</div>
      <table class="table-reglements">
        <tr>
          <td class="reglement-label">' . htmlspecialchars(strtoupper($type_paiement)) . '</td>
          <td class="reglement-valeur">' . number_format($montant_total, 0, ',', ' ') . '</td>
        </tr>
        <tr class="ligne-total-reglement">
          <td class="reglement-label">TOTAL ESP&Egrave;CES</td>
          <td class="reglement-valeur">' . number_format($montant_total, 0, ',', ' ') . '</td>
        </tr>
        <tr class="ligne-ecart">
          <td class="reglement-label">&Eacute;CART CAISSE</td>
          <td class="reglement-valeur">0</td>
        </tr>
      </table>
    </div>
    <div class="divider-dashed"></div>
    <div class="center bold" style="font-size:8pt;">Merci et bonne journ&eacute;e !</div>
    <div class="center" style="font-size:7pt;margin-top:3px;">--- FIN DU TICKET ---</div>
  </div>
</div>
</body>
</html>';
        $html_file = sys_get_temp_dir() . "\\temp_pos_facture_client.html";
        @file_put_contents($html_file, $html);
        @file_put_contents(sys_get_temp_dir() . "\\temp_pos_facture_client.htm", $html);
        $modeleEsc = null;
        if ($type_impression !== 'RECAP') {
            $donneesTicket = \Pos\Services\TicketModeles::donneesCommande($entete, $lignes, 'FACTURE', true);
            $modeleEsc = \Pos\Services\TicketModeles::rendre('facture', $donneesTicket);
            if ($modeleEsc === null) {
                $modeleEsc = \Pos\Services\TicketsPro::vente($donneesTicket);
            }
        }
        $esc = "\x1B\x40";        // Initialize printer
        $esc .= "\x1B\x74\x13";   // Code page Windows-1252 (accents FR)
        $esc .= "\x1B\x61\x01";   // Centrage
        $esc .= "\x1B\x45\x01\x1D\x21\x01"; // Bold + Double height
        $esc .= \Pos\Core\Config::getInstance()->getNomEntreprise() . "\n";
        $esc .= "\x1D\x21\x00\x1B\x45\x00";
        $esc .= "\x1B\x45\x01";
        $esc .= $titre_document . "\n";
        $esc .= "\x1B\x45\x00";
        $esc .= "du " . $date_str . " a " . $date_str . "\n";
        $esc .= "------------------------------------------\n";
        $esc .= "\x1B\x61\x00";
        $esc .= format_ligne_escpos("Date : " . $date_str, "Caisse " . $caisse_fmt, 42);
        $esc .= "Heure : " . $heure_str . "\n";
        $esc .= "\x1B\x45\x01Point de vente :\n\x1B\x45\x00";
        $esc .= $point_de_vente . "\n";
        $esc .= "\x1B\x45\x01Caissier :\x1B\x45\x00 " . $vendeur . ($serveur ? " (Serv: " . $serveur . ")" : "") . "\n";
        $esc .= "\x1B\x61\x01\x1B\x45\x01\x1D\x21\x11";
        $esc .= "TICKET N: " . $num_ticket . "\n";
        $esc .= "\x1D\x21\x00\x1B\x45\x00\x1B\x61\x00";
        $esc .= "Piece: " . $num_piece . "\n";
        if ($type_vente == 'vente_direct') {
            $esc .= "VENTE DIRECT - A EMPORTER\n";
        } else {
            $esc .= "TABLE: " . $num_table . "\n";
        }
        if (!empty($biper)) {
            $esc .= "BEEPER: " . $biper . "\n";
        }
        $esc .= "------------------------------------------\n";
        foreach ($lignes as $l) {
            $design = trim($l['design_article']);
            $qte    = (int)$l['quantite'];
            $mnt    = number_format((float)$l['montant'], 0, '', ' ') . ' Ar';
            $left   = $qte . "x " . substr($design, 0, 26);
            $esc   .= format_ligne_escpos($left, $mnt, 42);
        }
        $esc .= "------------------------------------------\n";
        $esc .= "\x1B\x45\x01\x1D\x21\x01";
        $esc .= format_ligne_escpos("TOTAL:", number_format($montant_total, 0, '', ' ') . " Ar", 42);
        $esc .= "\x1D\x21\x00\x1B\x45\x00";
        $esc .= format_ligne_escpos("Mode paiement:", $type_paiement, 42);
        $esc .= "------------------------------------------\n";
        $esc .= "\x1B\x61\x01";
        $esc .= "Merci et bonne journee !\n";
        $esc .= "--- FIN DU TICKET ---\n\n\n\n";
        $esc .= "\x1D\x56\x41\x10";
        if ($modeleEsc !== null) {
            $esc = $modeleEsc;   // modèle de l'éditeur de tickets : déjà en octets, sans conversion de texte
        }
        if (stripos($type_paiement, 'espece') !== false || stripos($type_paiement, 'cash') !== false) {
            $esc .= "\x1B\x70\x00\x19\xFA";
            $esc .= "\x1B\x70\x01\x19\xFA";
        }
        if ($modeleEsc === null && function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'CP1252//TRANSLIT', $esc);
            if ($converted !== false) {
                $esc = $converted;
            }
        }
        $tempEscFile = sys_get_temp_dir() . "\\ticket_" . preg_replace('/[^a-zA-Z0-9_-]/', '', $num_piece) . "_" . time() . "_" . mt_rand(100, 999) . ".raw";
        @file_put_contents($tempEscFile, $esc);
        $psScript = $config->getWwwRoot() . '/pos/printing/print_raw.ps1';
        if (file_exists($psScript)) {
            $cmd = 'start /B "" cmd /c powershell.exe -NoProfile -ExecutionPolicy Bypass -File "' . $psScript . '" -PrinterName "' . $config->getPrinter('cash') . '" -FilePath "' . $tempEscFile . '" ^& del /Q "' . $tempEscFile . '" >NUL 2>&1';
            @pclose(@popen($cmd, 'r'));
        } else {
            @unlink($tempEscFile);
        }
        $logFile = $config->getLogDir() . '/log_' . date("d-m-Y") . ".txt";
        $logMsg  = " - " . date("d/m/Y H:i:s") . " [u : " . $vendeur . "] [PRINT TICKET SILENCIEUX OK] [Ticket " . $num_ticket . ", Piece " . $num_piece . "]!\r\n";
        @file_put_contents($logFile, $logMsg, FILE_APPEND);
        return true;
    }
    /**
     * Bons de commande : découpage réglé dans admin_bons.php (voir \Pos\Services\BonGroupes).
     * Un regroupement = un bon, sorti sur chacune de ses imprimantes ; une famille non classée part
     * dans le regroupement par défaut ; un regroupement inactif n'imprime pas de bon.
     */
    /**
     * Anciens noms de bons encore appelés par les écrans (bons/bon_*.php) : ramenés aux regroupements d'origine.
     * Un nom qui ne correspond à aucun regroupement (ex. ADDITION) reçoit toutes les lignes de la commande.
     */
    function bon_secteur_normalise($titre_secteur) {
        $secteur = strtoupper(trim($titre_secteur));
        $alias = ['DESSERT_BOISSON' => 'BOISSON', 'JUS' => 'BOISSON', 'PATISSERIE' => 'CUISINE', 'PLAT' => 'CUISINE'];
        return isset($alias[$secteur]) ? $alias[$secteur] : $secteur;
    }
    /** Lignes de la commande à imprimer (hors lignes annulées), avec la famille de l'article. */
    function bon_lignes_commande($conn, $num_piece) {
        $sql_l = "SELECT L.*, UPPER(LTRIM(RTRIM(A.FA_CodeFamille))) AS sect_famille
                  FROM commande_lignes L
                  LEFT JOIN F_ARTICLE A ON A.AR_Ref = L.ref_article
                  WHERE L.num_piece = ? AND L.offert <> 3";
        $stmt_l = sqlsrv_query($conn, $sql_l, [$num_piece]);
        $lignes = [];
        if ($stmt_l !== false) {
            while ($row = sqlsrv_fetch_array($stmt_l, SQLSRV_FETCH_ASSOC)) {
                $lignes[] = $row;
            }
        }
        // Un supplément sort sur le bon de son plat, juste dessous (voir SupplementService::regrouper).
        return \Pos\Services\SupplementService::regrouper($lignes, ['sect_famille']);
    }
    /**
     * Répartition d'une commande en bons : une entrée par regroupement actif qui a au moins une ligne,
     * dans l'ordre des regroupements. Chaque entrée : array('groupe' => ..., 'lignes' => ...).
     */
    function bon_repartition($conn, $num_piece) {
        $cfg = \Pos\Services\BonGroupes::charger();
        $par_groupe = [];
        foreach (bon_lignes_commande($conn, $num_piece) as $l) {
            $id = \Pos\Services\BonGroupes::groupeDeFamille($cfg, $l['sect_famille']);
            if ($id === null || !isset($cfg['groupes'][$id])) {
                $id = 0;
            }
            $par_groupe[$id][] = $l;
        }
        $bons = [];
        foreach ($cfg['groupes'] as $id => $groupe) {
            if ($groupe['actif'] && !empty($par_groupe[$id])) {
                $bons[] = ['groupe' => $groupe, 'lignes' => $par_groupe[$id]];
            }
        }
        if (!empty($par_groupe[0])) {
            // Aucun regroupement par défaut : les lignes non classées sortent quand même, sur la caisse.
            $bons[] = [
                'groupe' => ['id' => 0, 'nom' => 'DIVERS', 'actif' => true, 'par_defaut' => false, 'ordre' => 999,
                                  'imprimantes' => [\Pos\Core\Config::getInstance()->getPrinter('cash')]],
                'lignes' => $par_groupe[0],
            ];
        }
        return $bons;
    }
    /** Lignes du bon demandé par son nom ; un nom sans regroupement reçoit toutes les lignes. */
    function bon_lignes_secteur($conn, $num_piece, $titre_secteur) {
        $cfg = \Pos\Services\BonGroupes::charger();
        $id = \Pos\Services\BonGroupes::groupeParNom($cfg, bon_secteur_normalise($titre_secteur));
        $lignes = bon_lignes_commande($conn, $num_piece);
        if ($id === null) {
            return $lignes;
        }
        return array_values(array_filter($lignes, function ($l) use ($cfg, $id) {
            return \Pos\Services\BonGroupes::groupeDeFamille($cfg, $l['sect_famille']) === $id;
        }));
    }
    /** Contenu ESC/POS d'un bon. */
    function bon_contenu_escpos($entete, $titre, $lignes) {
        // Modèle dessiné dans l'éditeur de tickets (admin) : il remplace ce bon s'il est affecté.
        $emploi = \Pos\Services\TicketModeles::emploiDuBon($titre);
        if ($emploi !== '') {
            $donneesBon = \Pos\Services\TicketModeles::donneesCommande($entete, $lignes, strtoupper($titre), $emploi === 'addition');
            $modele = \Pos\Services\TicketModeles::rendre($emploi, $donneesBon);
            if ($modele !== null) {
                return $modele;
            }
        }
        // Mise en page par défaut (image) ; le bon texte ci-dessous sert de secours.
        $donneesBon = \Pos\Services\TicketModeles::donneesCommande($entete, $lignes, strtoupper($titre), $emploi === 'addition');
        $pro = strtoupper(trim($titre)) === 'ADDITION' ? \Pos\Services\TicketsPro::addition($donneesBon) : \Pos\Services\TicketsPro::bon($titre, $donneesBon);
        if ($pro !== null) {
            return $pro;
        }
        $num_ticket = !empty($entete['num_ticket']) ? $entete['num_ticket'] : '---';
        $num_table  = !empty($entete['num_table']) ? $entete['num_table'] : '0';
        $biper      = !empty($entete['biper']) ? $entete['biper'] : '';
        $type_vente = !empty($entete['type_vente']) ? $entete['type_vente'] : 'vente_direct';
        $esc = "\x1B\x40\x1B\x74\x13";
        $esc .= "\x1B\x61\x01\x1B\x45\x01\x1D\x21\x11";
        $esc .= "BON " . $titre . "\n";
        $esc .= "TICKET N: " . $num_ticket . "\n";
        $esc .= "\x1D\x21\x00\x1B\x45\x00";
        $esc .= date("d/m/Y H:i:s") . "\n";
        $esc .= ($type_vente == 'vente_direct' ? "A EMPORTER" : "TABLE: " . $num_table) . ($biper ? " | BIP: " . $biper : "") . "\n";
        $esc .= "------------------------------------------\n";
        $esc .= "\x1B\x61\x00\x1B\x45\x01";
        foreach ($lignes as $l) {
            $esc .= (int)$l['quantite'] . "x " . trim($l['design_article']) . "\n";
            if (!empty($l['commentaire'])) {
                $esc .= "   >> " . trim($l['commentaire']) . "\n";
            }
        }
        $esc .= "\x1B\x45\x00";
        $esc .= "------------------------------------------\n\n\n\n";
        $esc .= "\x1D\x56\x41\x10";
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'CP1252//TRANSLIT', $esc);
            if ($converted !== false) {
                $esc = $converted;
            }
        }
        return $esc;
    }
    /** Dépose un bon dans la file du watcher (cashprinter_watcher.ps1), une fois par imprimante. */
    function bon_envoyer($esc, $imprimantes) {
        $ok = false;
        foreach ($imprimantes as $nom) {
            $printer = new \Pos\Services\ThermalPrinter($nom);
            if ($printer->printRaw($esc)) {
                $ok = true;
            }
        }
        return $ok;
    }
    function bon_entete($conn, $num_piece) {
        if (!$conn || empty($num_piece)) {
            return null;
        }
        $stmt_e = sqlsrv_query($conn, "SELECT TOP 1 * FROM commandes WHERE num_piece = ?", [$num_piece]);
        if ($stmt_e === false) {
            return null;
        }
        $entete = sqlsrv_fetch_array($stmt_e, SQLSRV_FETCH_ASSOC);
        return $entete ? $entete : null;
    }
    /**
     * Imprime un seul bon, désigné par son nom (routes ?cuisine, ?pizza, ?glace, ?addition…).
     * Regroupement connu : ses lignes, sur ses imprimantes (rien s'il est inactif).
     * Nom inconnu (ADDITION, CACHEBOUCHE…) : toute la commande, sur l'imprimante de caisse.
     */
    function imprimer_bon_cuisine_direct($conn, $num_piece, $titre_secteur = 'CUISINE') {
        $entete = bon_entete($conn, $num_piece);
        if ($entete === null) {
            return false;
        }
        $lignes = bon_lignes_secteur($conn, $num_piece, $titre_secteur);
        if (empty($lignes)) return false;
        $cfg = \Pos\Services\BonGroupes::charger();
        $id = \Pos\Services\BonGroupes::groupeParNom($cfg, bon_secteur_normalise($titre_secteur));
        if ($id !== null) {
            $groupe = $cfg['groupes'][$id];
            if (!$groupe['actif']) {
                return false;
            }
            $titre = $groupe['nom'];
            $imprimantes = \Pos\Services\BonGroupes::imprimantesEffectives($groupe);
        } else {
            $titre = strtoupper(trim($titre_secteur));
            $imprimantes = [\Pos\Core\Config::getInstance()->getPrinter('cash')];
        }
        return bon_envoyer(bon_contenu_escpos($entete, $titre, $lignes), $imprimantes);
    }
    /**
     * Imprime tous les bons d'une commande : un bon par regroupement qui contient au moins une ligne.
     */
    function imprimer_bons_commande($conn, $num_piece) {
        $entete = bon_entete($conn, $num_piece);
        if ($entete === null) {
            return false;
        }
        $ok = false;
        foreach (bon_repartition($conn, $num_piece) as $bon) {
            $esc = bon_contenu_escpos($entete, $bon['groupe']['nom'], $bon['lignes']);
            if (bon_envoyer($esc, \Pos\Services\BonGroupes::imprimantesEffectives($bon['groupe']))) {
                $ok = true;
            }
        }
        return $ok;
    }
}
?>