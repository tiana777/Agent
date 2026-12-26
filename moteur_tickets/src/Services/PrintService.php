<?php
/**
 * POS - Service d'Impression (file d'attente + ESC/POS)
 * Source legacy : printing/print_queue_watcher.ps1, print_ticket_worker.php
 */
namespace Pos\Services;
use Pos\Core\Database;
class PrintService
{
    private $db;
    private $queueDir;
    private $printer;
    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->queueDir = dirname(dirname(__DIR__)) . '/www/pos/pages/print_queue';
        $this->printer = new ThermalPrinter(\Pos\Core\Config::getInstance()->getPrinter('cash'));
    }
    /**
     * Met en file une impression (job JSON traité par print_queue_watcher.ps1).
     */
    public function enqueue($numPiece, $typeImpression = 'ticket')
    {
        if (!is_dir($this->queueDir)) {
            @mkdir($this->queueDir, 0777, true);
        }
        $job = [
            'num_piece'       => $numPiece,
            'type_impression' => $typeImpression,
            'created_at'      => date('c'),
        ];
        $file = $this->queueDir . '/job_' . $numPiece . '_' . $typeImpression . '_' . uniqid() . '.json';
        $ok = (bool)file_put_contents($file, json_encode($job, JSON_UNESCAPED_UNICODE));
        return ['queued' => $ok, 'file' => $ok ? $file : null];
    }
    /**
     * Impression directe (sans file) d'un ticket de caisse.
     */
    public function printReceipt($numPiece)
    {
        $entete = $this->db->queryOne("SELECT * FROM commandes WHERE num_piece = ?", [$numPiece]);
        if ($entete === null) {
            return false;
        }
        $lignes = $this->db->query(
            "SELECT * FROM commande_lignes WHERE num_piece = ? AND ISNULL(offert, 0) <> 3",
            [$numPiece]
        );
        $raw = $this->printer->buildReceipt($entete, $lignes);
        return $this->printer->printRaw($raw);
    }
}