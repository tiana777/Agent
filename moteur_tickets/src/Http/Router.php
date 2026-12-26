<?php
/**
 * POS - Routeur API JSON (front controller)
 * Usage : pos_api.php?action=<action>&...
 */
namespace Pos\Http;
use Pos\Core\Config;
use Pos\Core\Database;
use Pos\Services\AuthService;
use Pos\Services\CatalogService;
use Pos\Services\OrderService;
use Pos\Services\PaymentService;
use Pos\Services\TableService;
use Pos\Services\PrintService;
use Pos\Services\ReportService;
use Pos\Services\BilletageService;
use Pos\Services\BorneService;
class Router
{
    private $params;
    public function __construct()
    {
        $this->params = array_merge($_GET, $_POST);
    }
    private function p($key, $default = null)
    {
        return isset($this->params[$key]) ? $this->params[$key] : $default;
    }
    private function intp($key, $default = 0)
    {
        return (int)$this->p($key, $default);
    }
    private function assertSalesRegisterOpen($numPiece, $pointDeVente, $caisse)
    {
        $db = Database::getInstance();
        $numPiece = trim((string)$numPiece);
        $pointDeVente = trim((string)$pointDeVente);
        $caisse = trim((string)$caisse);
        if ($numPiece !== '') {
            $orders = $db->query(
                "SELECT TOP 1 point_de_vente, caisse
                 FROM commandes
                 WHERE num_piece = ?",
                [$numPiece]
            );
            if ($orders === false) {
                Response::error('Impossible de vérifier la caisse de la commande.', 500);
            }
            if (!empty($orders)) {
                $pointDeVente = trim((string)$orders[0]['point_de_vente']);
                $caisse = trim((string)$orders[0]['caisse']);
            }
        }
        if ($pointDeVente === '' || $caisse === '') {
            Response::error('Le point de vente ou la caisse est manquant.', 400);
        }
        // Clôture par SESSION : la caisse est fermée pour la session couverte par un billetage (RAZ).
        if (\Pos\Services\JourComptable::caisseCloturee($pointDeVente, $caisse)) {
            Response::error(
                'Billetage déjà effectué pour cette caisse. Les ventes sont clôturées.',
                409
            );
        }
    }
    public function dispatch($action)
    {
        Database::getInstance();
        $config = Config::getInstance();
        $pv = $this->p('point_de_vente', $config->getPointDeVente());
        $caisse = $this->p('caisse', '1');
        switch ($action) {
            case 'login':
                $svc = new AuthService();
                $res = $svc->login($this->p('caisse'), $this->p('bipper'), $pv);
                Response::success($res);
                break;
            case 'logout':
                (new AuthService())->logout();
                Response::success(null, 'Déconnecté');
                break;
            case 'session':
                Response::success([
                    'caisse'   => isset($_SESSION['caisse']) ? $_SESSION['caisse'] : null,
                    'nom'      => isset($_SESSION['nom']) ? $_SESSION['nom'] : null,
                    'profil'   => isset($_SESSION['profil']) ? $_SESSION['profil'] : null,
                    'point_de_vente' => $pv,
                ]);
                break;
            case 'categories':
                Response::success((new CatalogService())->getCategories());
                break;
            case 'articles':
                Response::success((new CatalogService())->getArticlesByCategory($this->intp('category_id')));
                break;
            case 'search':
                Response::success((new CatalogService())->searchArticles($this->p('q', '')));
                break;
            case 'tables':
                Response::success((new TableService())->getTables($pv));
                break;
            case 'bippers':
                Response::success((new TableService())->getBippers($pv));
                break;
            case 'serveurs':
                Response::success((new TableService())->getServeurs($pv));
                break;
            case 'active_orders':
                Response::success((new OrderService())->getActiveOrders($caisse, $pv));
                break;
            case 'order':
                Response::success((new OrderService())->getOrder($this->p('num_piece')));
                break;
            case 'create_order':
                $this->assertSalesRegisterOpen('', $pv, $caisse);
                Response::success((new OrderService())->createOrder(
                    $this->p('type_vente', 'table'),
                    $this->p('num_table'),
                    $caisse,
                    $pv,
                    $this->p('biper'),
                    $this->p('serveur')
                ));
                break;
            case 'add_line':
                $numPiece = $this->p('num_piece');
                $this->assertSalesRegisterOpen($numPiece, $pv, $caisse);
                Response::success((new OrderService())->addLine(
                    $numPiece,
                    $this->p('ref_article'),
                    $this->intp('quantite', 1)
                ));
                break;
            case 'change_qty':
                $numPiece = $this->p('num_piece');
                $this->assertSalesRegisterOpen($numPiece, $pv, $caisse);
                Response::success((new OrderService())->changeQty(
                    $numPiece,
                    $this->p('ref_article'),
                    $this->intp('quantite')
                ));
                break;
            case 'remove_line':
                $numPiece = $this->p('num_piece');
                $this->assertSalesRegisterOpen($numPiece, $pv, $caisse);
                Response::success((new OrderService())->removeLine(
                    $numPiece,
                    $this->p('ref_article')
                ));
                break;
            case 'set_offert':
                $numPiece = $this->p('num_piece');
                $this->assertSalesRegisterOpen($numPiece, $pv, $caisse);
                Response::success((new OrderService())->setOffert(
                    $numPiece,
                    $this->p('ref_article'),
                    $this->p('commentaire', '')
                ));
                break;
            case 'transfer_table':
                $numPiece = $this->p('num_piece');
                $this->assertSalesRegisterOpen($numPiece, $pv, $caisse);
                Response::success((new OrderService())->transferTable(
                    $numPiece,
                    $this->p('nouvelle_table')
                ));
                break;
            case 'pay':
                $numPiece = $this->p('num_piece');
                $this->assertSalesRegisterOpen($numPiece, $pv, $caisse);
                Response::success((new PaymentService())->pay(
                    $numPiece,
                    $this->p('type_paiement', 'ESPECES'),
                    $this->p('infos_paiement', ''),
                    $this->p('offert'),
                    $this->p('commentaire', '')
                ));
                break;
            case 'print':
                Response::success((new PrintService())->enqueue(
                    $this->p('num_piece'),
                    $this->p('type_impression', 'ticket')
                ));
                break;
            case 'z_report':
                Response::success((new ReportService())->getZReport(
                    $this->p('date_start'),
                    $this->p('date_end'),
                    $pv,
                    $this->p('caisse')
                ));
                break;
            case 'sales_summary':
                Response::success((new ReportService())->getSalesSummaryByFamily(
                    $this->p('date_start'),
                    $this->p('date_end'),
                    $pv,
                    $this->p('caisse')
                ));
                break;
            case 'payment_breakdown':
                Response::success((new ReportService())->getPaymentBreakdown(
                    $this->p('date_start'),
                    $this->p('date_end'),
                    $pv,
                    $this->p('caisse')
                ));
                break;
            case 'billetage_save':
                $billetage = $this->params;
                if (empty($billetage['num_pv'])) {
                    $billetage['num_pv'] = $pv;
                }
                Response::success((new BilletageService())->save($billetage));
                break;
            case 'billetage_total':
                Response::success((new BilletageService())->getTotal($this->p('date_start'), $this->p('date_end'), $pv, $this->p('caisse')));
                break;
            case 'borne_orders':
                Response::success((new BorneService())->getActiveOrders($caisse, $pv));
                break;
            default:
                Response::error('Action inconnue: ' . $action, 404);
        }
    }
}