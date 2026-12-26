<?php
/**
 * POS - Service Catalogue (F_CATALOGUE / F_ARTICLE)
 * Source legacy : ajax_categorie.php (EXEC proc_famille), ajax_produit.php, gestion_article.php (supprimée, remplacée par admin_articles.php)
 */
namespace Pos\Services;
use Pos\Core\Database;
class CatalogService
{
    private $db;
    public function __construct()
    {
        $this->db = Database::getInstance();
    }
    /**
     * Catégories / familles. Parité legacy via EXEC proc_famille,
     * repli sur F_CATALOGUE si la procédure est absente.
     */
    public function getCategories()
    {
        $rows = $this->db->query("EXEC proc_famille");
        if (is_array($rows) && count($rows) > 0) {
            return $rows;
        }
        return $this->db->query("SELECT CL_No, CL_Intitule, CL_Code FROM F_CATALOGUE ORDER BY CL_Intitule ASC");
    }
    /**
     * Articles d'une catégorie (parité legacy : cbCL_No1 ou CL_No1, cbFlag=0).
     */
    public function getArticlesByCategory($clNo)
    {
        $sql = "SELECT AR_Ref, AR_Design, AR_PrixVen, AR_Photo, CL_No1, cbCL_No1
                FROM F_ARTICLE
                WHERE (cbCL_No1 = ? OR CL_No1 = ?) AND cbFlag = 0 AND ISNULL(AR_Sommeil, 0) = 0
                ORDER BY AR_Design ASC";
        return $this->db->query($sql, [$clNo, $clNo]);
    }
    /**
     * Recherche par mot-clé (design ou référence).
     */
    public function searchArticles($keyword)
    {
        $param = '%' . $keyword . '%';
        $sql = "SELECT TOP 50 AR_Ref, AR_Design, AR_PrixVen, CL_No1
                FROM F_ARTICLE
                WHERE (AR_Design LIKE ? OR AR_Ref LIKE ?) AND cbFlag = 0 AND ISNULL(AR_Sommeil, 0) = 0
                ORDER BY AR_Design ASC";
        return $this->db->query($sql, [$param, $param]);
    }
    /**
     * Création / mise à jour d'un article.
     */
    public function saveArticle($data)
    {
        $ref = isset($data['AR_Ref']) ? trim($data['AR_Ref']) : '';
        $design = isset($data['AR_Design']) ? trim($data['AR_Design']) : '';
        $prix = isset($data['AR_PrixVen']) ? (float)$data['AR_PrixVen'] : 0;
        $clNo = isset($data['CL_No1']) ? $data['CL_No1'] : (isset($data['cbCL_No1']) ? $data['cbCL_No1'] : 0);
        if ($ref === '' || $design === '') {
            return false;
        }
        $exists = $this->db->queryOne("SELECT AR_Ref FROM F_ARTICLE WHERE AR_Ref = ?", [$ref]);
        if ($exists !== null) {
            return $this->db->execute(
                "UPDATE F_ARTICLE SET AR_Design = ?, AR_PrixVen = ?, CL_No1 = ?, cbCL_No1 = ? WHERE AR_Ref = ?",
                [$design, $prix, $clNo, $clNo, $ref]
            );
        }
        return $this->db->execute(
            "INSERT INTO F_ARTICLE (AR_Ref, AR_Design, AR_PrixVen, CL_No1, cbCL_No1, cbFlag, AR_Sommeil)
             VALUES (?, ?, ?, ?, ?, 0, 0)",
            [$ref, $design, $prix, $clNo, $clNo]
        );
    }
    /**
     * Active / désactive (mise en sommeil) un article.
     */
    public function toggleSommeil($ref, $sommeil)
    {
        return $this->db->execute(
            "UPDATE F_ARTICLE SET AR_Sommeil = ? WHERE AR_Ref = ?",
            [(int)$sommeil, $ref]
        );
    }
}