<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/helpers/bootstrap.php';

use App\Core\Auth\Auth;
use App\Core\Database\Connection;
use App\Core\MultiCompany\CompanyScope;
use App\Core\Permissions\PermissionService;

Auth::requireLogin();
$user = Auth::user();
$userId = (int) $user['id'];
$pdo = Connection::get();
$marketId = filter_input(INPUT_GET, 'market_id', FILTER_VALIDATE_INT)
    ?: filter_input(INPUT_POST, 'market_id', FILTER_VALIDATE_INT);
if (!$marketId) { http_response_code(400); exit('Marché manquant.'); }

$isAllCompaniesView = (($_SESSION['company_view'] ?? '') === 'all');
$companyId = CompanyScope::currentId($userId);
$companyIds = array_map(static fn(array $c): int => (int)$c['id'], CompanyScope::accessible($userId));
$requestedCompanyId = filter_input(INPUT_GET, 'company', FILTER_VALIDATE_INT)
    ?: filter_input(INPUT_POST, 'company_id', FILTER_VALIDATE_INT);
$detailCompanyId = $isAllCompaniesView ? (int)$requestedCompanyId : (int)$companyId;
if (!$detailCompanyId || !in_array($detailCompanyId, $companyIds, true) || !CompanyScope::canAccess($userId, $detailCompanyId)) {
    http_response_code(403); exit('Société non autorisée.');
}
if (!PermissionService::allows($userId, $detailCompanyId, 'marches.view')) {
    http_response_code(403); exit('Accès non autorisé.');
}

$marketQuery = $pdo->prepare(
    'SELECT m.id, m.company_id, m.internal_reference, m.object, m.current_phase_id,
            m.is_archived, p.phase_name AS phase_label, c.code AS company_code
     FROM markets m
     INNER JOIN market_phases p ON p.id=m.current_phase_id
     INNER JOIN companies c ON c.id=m.company_id
     WHERE m.id=? AND m.company_id=? LIMIT 1'
);
$marketQuery->execute([$marketId, $detailCompanyId]);
$market = $marketQuery->fetch(PDO::FETCH_ASSOC);
if (!$market) { http_response_code(404); exit('Marché introuvable.'); }
if ((int)$market['is_archived'] === 1 || !in_array((int)$market['current_phase_id'], [3,4], true)) {
    http_response_code(403); exit('La Check-list est accessible uniquement pour un marché actif en phase Pour étude ou Étude & présentation.');
}
$canEdit = !$isAllCompaniesView && PermissionService::allows($userId, $detailCompanyId, 'marches.update');
$canValidate = !$isAllCompaniesView && (int)$market['current_phase_id'] === 4
    && PermissionService::allows($userId, $detailCompanyId, 'marches.validate');
$canReopen = !$isAllCompaniesView && PermissionService::allows($userId, $detailCompanyId, 'marches.checklist.reopen');

$checklistQuery = $pdo->prepare('SELECT * FROM market_checklists WHERE market_id=? AND company_id=? LIMIT 1');
$checklistQuery->execute([$marketId, $detailCompanyId]);
$checklist = $checklistQuery->fetch(PDO::FETCH_ASSOC);
if (!$checklist) {
    $create = $pdo->prepare('INSERT INTO market_checklists (market_id,company_id,created_by) VALUES (?,?,?)');
    $create->execute([$marketId, $detailCompanyId, $userId]);
    $checklistId = (int)$pdo->lastInsertId();
    $checklist = ['id'=>$checklistId,'is_validated'=>0,'validated_by'=>null,'validated_at'=>null];
    $hist = $pdo->prepare('INSERT INTO market_checklist_history (checklist_id,event_type,event_details,changed_by) VALUES (?,?,?,?)');
    $hist->execute([$checklistId,'CREATED','Création de la Check-list du marché.',$userId]);
}
$checklistId = (int)$checklist['id'];

$categoriesQuery = $pdo->query(
    'SELECT id,category_code,category_name,sort_order FROM market_checklist_categories WHERE is_active=1 ORDER BY sort_order,id'
);
$categories = $categoriesQuery->fetchAll(PDO::FETCH_ASSOC);
$itemsQuery = $pdo->prepare(
    'SELECT i.*, c.category_code, c.category_name FROM market_checklist_items i
     INNER JOIN market_checklist_categories c ON c.id=i.category_id
     WHERE i.is_active=1 ORDER BY c.sort_order,i.sort_order,i.id'
);
$itemsQuery->execute();
$items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
$entriesQuery = $pdo->prepare('SELECT * FROM market_checklist_entries WHERE checklist_id=?');
$entriesQuery->execute([$checklistId]);
$entries = [];
foreach ($entriesQuery->fetchAll(PDO::FETCH_ASSOC) as $entry) $entries[(int)$entry['item_id']] = $entry;

$workflowCategories = array_values(array_filter($categories, static fn(array $c): bool => ($c['category_code'] ?? '') !== 'AFTER_AWARD'));
$workflowCategories = array_values(array_filter($workflowCategories, static function(array $c) use ($items): bool {
    foreach ($items as $item) if ((int)$item['category_id'] === (int)$c['id']) return true;
    return false;
}));
$currentCategoryCode = (string)($_GET['step'] ?? $_POST['current_category'] ?? ($workflowCategories[0]['category_code'] ?? ''));
$currentCategoryIndex = 0;
foreach ($workflowCategories as $idx => $cat) if ((string)$cat['category_code'] === $currentCategoryCode) { $currentCategoryIndex = $idx; break; }
$currentCategory = $workflowCategories[$currentCategoryIndex] ?? null;
$isLastWorkflowCategory = $currentCategory !== null && $currentCategoryIndex === count($workflowCategories) - 1;
$categoryCompletionErrors = static function(array $category, array $allItems, array $allEntries): array {
    $errors = [];
    foreach ($allItems as $item) {
        if ((int)$item['category_id'] !== (int)$category['id']) continue;
        $iid = (int)$item['id']; $entry = $allEntries[$iid] ?? [];
        $isTools = strtoupper((string)($item['category_code'] ?? '')) === 'TOOLS' || strtolower(trim((string)($item['category_name'] ?? ''))) === 'outils';
        // Tous les éléments du workflow sont obligatoires.
        $required = 1;
        $attachmentRequired = $isTools ? 0 : (($entry['attachment_required_override'] ?? null) === null ? (int)$item['attachment_required'] : (int)$entry['attachment_required_override']);
        $status = (string)($entry['status'] ?? 'TO_CHECK');
        if ($status !== 'COMPLIANT') $errors[] = (string)$item['item_code'].' : case obligatoire à cocher (Conforme)';
        if (!$isTools && $required && $attachmentRequired && empty($entry['attachment_path'])) $errors[] = (string)$item['item_code'].' : justificatif obligatoire manquant';
    }
    return $errors;
};

if (isset($_GET['download'])) {
    $downloadId = filter_input(INPUT_GET, 'download', FILTER_VALIDATE_INT);
    $downloadQuery = $pdo->prepare('SELECT attachment_path,attachment_original_name FROM market_checklist_entries WHERE id=? AND checklist_id=? LIMIT 1');
    $downloadQuery->execute([$downloadId,$checklistId]);
    $download = $downloadQuery->fetch(PDO::FETCH_ASSOC);
    $base = realpath(__DIR__ . '/uploads/market-checklists');
    $file = $download && $base ? realpath(__DIR__ . '/' . $download['attachment_path']) : false;
    if (!$file || !$base || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
        http_response_code(404); exit('Justificatif introuvable.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($file));
    header('Content-Disposition: attachment; filename="' . rawurlencode((string)$download['attachment_original_name']) . '"');
    readfile($file); exit;
}

$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? 'save');
    $uploadedFiles = [];
    try {
        if ($action === 'reopen') {
            if (!$canReopen) throw new RuntimeException('Vous ne disposez pas du droit de réouverture de la Check-list.');
            $reason = trim((string)($_POST['reopen_reason'] ?? ''));
            if ($reason === '') throw new RuntimeException('Le motif de réouverture est obligatoire.');
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT is_validated FROM market_checklists WHERE id=? AND market_id=? AND company_id=? FOR UPDATE');
            $lock->execute([$checklistId,$marketId,$detailCompanyId]);
            if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Cette Check-list est déjà ouverte.');
            $pdo->prepare('UPDATE market_checklists SET is_validated=0 WHERE id=? AND is_validated=1')->execute([$checklistId]);
            $pdo->prepare('INSERT INTO market_checklist_history (checklist_id,event_type,event_details,changed_by) VALUES (?,?,?,?)')
                ->execute([$checklistId,'REOPENED',$reason,$userId]);
            $pdo->commit();
            header('Location: market_checklist.php?market_id='.$marketId.'&company='.$detailCompanyId.'&step='.rawurlencode((string)($workflowCategories[0]['category_code'] ?? '')).'&reopened=1'); exit;
        }
        if ((int)$checklist['is_validated'] === 1) throw new RuntimeException('Cette Check-list est verrouillée après validation.');
        if (!$canEdit) throw new RuntimeException('Vous disposez uniquement du droit de consultation.');

        if (!$currentCategory) throw new RuntimeException('Catégorie de Check-list invalide.');
        if ((string)($_POST['current_category'] ?? '') !== (string)$currentCategory['category_code']) throw new RuntimeException('La catégorie demandée est invalide.');
        $allowedItemIds = [];
        foreach ($items as $allowedItem) {
            if ((int)$allowedItem['category_id'] === (int)$currentCategory['id']) $allowedItemIds[(int)$allowedItem['id']] = true;
        }
        if (!isset($_POST['items']) || !is_array($_POST['items'])) throw new RuntimeException('Données de Check-list invalides.');
        foreach ($_POST['items'] as $postedId => $postedData) {
            $postedIdInt = filter_var($postedId, FILTER_VALIDATE_INT);
            if ($postedIdInt === false || !isset($allowedItemIds[(int)$postedIdInt]) || !is_array($postedData)) {
                throw new RuntimeException('Un élément envoyé ne correspond pas à la catégorie affichée.');
            }
        }
        foreach ($allowedItemIds as $expectedId => $_) {
            if (!array_key_exists($expectedId, $_POST['items'])) throw new RuntimeException('La liste envoyée est incomplète. Rechargez la page.');
        }
        if (isset($_FILES['attachments']) && (!is_array($_FILES['attachments']) || !isset($_FILES['attachments']['error'], $_FILES['attachments']['tmp_name'], $_FILES['attachments']['size'], $_FILES['attachments']['name']) || !is_array($_FILES['attachments']['error']) || !is_array($_FILES['attachments']['tmp_name']) || !is_array($_FILES['attachments']['size']) || !is_array($_FILES['attachments']['name']))) {
            throw new RuntimeException('Données de téléversement invalides.');
        }
        $allowedStatuses = ['TO_CHECK','COMPLIANT'];
        $uploadRoot = __DIR__ . '/uploads/market-checklists/' . $detailCompanyId . '/' . $marketId;
        if (!is_dir($uploadRoot) && !mkdir($uploadRoot, 0775, true) && !is_dir($uploadRoot)) {
            throw new RuntimeException('Impossible de créer le dossier des justificatifs.');
        }
        $pdo->beginTransaction();
        $saveEntry = $pdo->prepare(
            'INSERT INTO market_checklist_entries
             (checklist_id,item_id,status,observations,is_required_override,attachment_required_override,attachment_path,attachment_original_name,updated_by)
             VALUES (?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE status=VALUES(status),observations=VALUES(observations),
             is_required_override=VALUES(is_required_override),attachment_required_override=VALUES(attachment_required_override),
             attachment_path=VALUES(attachment_path),attachment_original_name=VALUES(attachment_original_name),updated_by=VALUES(updated_by)'
        );
        $details = [];
        foreach ($items as $item) {
            $iid = (int)$item['id'];
            if (!isset($allowedItemIds[$iid])) continue;
            $posted = $_POST['items'][$iid];
            $status = (string)($posted['status'] ?? '');
            if (!in_array($status,$allowedStatuses,true)) throw new RuntimeException('Statut invalide pour : '.$item['item_label']);
            $observations = trim((string)($posted['observations'] ?? ''));
            $isToolsCategory = strtoupper(trim((string)($item['category_code'] ?? ''))) === 'TOOLS'
                || strtolower(trim((string)($item['category_name'] ?? ''))) === 'outils';
            // Dans Outils, les quatre marqueurs X sont fixes : obligatoire et justificatif requis.
            // Tous les éléments sont obligatoires, sans dérogation possible.
            $requiredOverride = 1;
            // Outils : les X sont des repères visuels fixes, sans saisie d'observation ni téléversement.
            $attachmentOverride = $isToolsCategory ? 0 : (($posted['attachment_required'] ?? '') === '' ? null : ((string)$posted['attachment_required']==='1' ? 1 : 0));
            if ($isToolsCategory) $observations = '';
            $old = $entries[$iid] ?? [];
            $path = $old['attachment_path'] ?? null;
            $original = $old['attachment_original_name'] ?? null;
            if (!$isToolsCategory && isset($_FILES['attachments']['error'][$iid]) && $_FILES['attachments']['error'][$iid] !== UPLOAD_ERR_NO_FILE) {
                if (!is_int($_FILES['attachments']['error'][$iid]) || $_FILES['attachments']['error'][$iid] !== UPLOAD_ERR_OK) throw new RuntimeException('Échec du téléversement pour : '.$item['item_label']);
                if (!isset($_FILES['attachments']['tmp_name'][$iid], $_FILES['attachments']['size'][$iid], $_FILES['attachments']['name'][$iid]) || !is_string($_FILES['attachments']['tmp_name'][$iid]) || !is_uploaded_file($_FILES['attachments']['tmp_name'][$iid])) throw new RuntimeException('Fichier téléversé invalide pour : '.$item['item_label']);
                if (!is_numeric($_FILES['attachments']['size'][$iid]) || (int)$_FILES['attachments']['size'][$iid] < 1 || (int)$_FILES['attachments']['size'][$iid] > 10*1024*1024) throw new RuntimeException('Fichier vide ou supérieur à 10 Mo : '.$item['item_label']);
                $tmp = $_FILES['attachments']['tmp_name'][$iid];
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
                $allowed = ['application/pdf'=>'pdf','application/msword'=>'doc','application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>'docx','image/jpeg'=>'jpg','image/png'=>'png'];
                if (!isset($allowed[$mime])) throw new RuntimeException('Format non autorisé pour : '.$item['item_label'].' (PDF, Word, JPG ou PNG).');
                $original = basename((string)$_FILES['attachments']['name'][$iid]);
                $stored = bin2hex(random_bytes(16)).'.'.$allowed[$mime];
                $destination = $uploadRoot.'/'.$stored;
                if (!move_uploaded_file($tmp,$destination)) throw new RuntimeException('Impossible d’enregistrer le justificatif : '.$item['item_label']);
                $uploadedFiles[] = $destination;
                $path = 'uploads/market-checklists/'.$detailCompanyId.'/'.$marketId.'/'.$stored;
            }
            $saveEntry->execute([$checklistId,$iid,$status,$observations,$requiredOverride,$attachmentOverride,$path,$original,$userId]);
            $details[] = $item['item_code'].':'.$status;
        }
        $pdo->prepare('INSERT INTO market_checklist_history (checklist_id,event_type,event_details,changed_by) VALUES (?,?,?,?)')
            ->execute([$checklistId,'SAVED',implode(' | ',$details),$userId]);
        if ($action === 'next') {
            if (!$currentCategory || $isLastWorkflowCategory) throw new RuntimeException('Aucune liste suivante n’est disponible.');
            $freshEntriesQ = $pdo->prepare('SELECT * FROM market_checklist_entries WHERE checklist_id=?');
            $freshEntriesQ->execute([$checklistId]); $freshEntries=[];
            foreach ($freshEntriesQ->fetchAll(PDO::FETCH_ASSOC) as $entry) $freshEntries[(int)$entry['item_id']]=$entry;
            $errors = $categoryCompletionErrors($currentCategory, $items, $freshEntries);
            if ($errors) throw new RuntimeException('Liste incomplète : '.implode(' ; ', $errors));
            $nextCategory = $workflowCategories[$currentCategoryIndex + 1];
            $pdo->prepare('INSERT INTO market_checklist_history (checklist_id,event_type,event_details,changed_by) VALUES (?,?,?,?)')
                ->execute([$checklistId,'CATEGORY_COMPLETED','Liste terminée : '.$currentCategory['category_name'].' ; ouverture : '.$nextCategory['category_name'],$userId]);
            $pdo->commit();
            header('Location: market_checklist.php?market_id='.$marketId.'&company='.$detailCompanyId.'&step='.rawurlencode((string)$nextCategory['category_code'])); exit;
        }
        if ($action === 'validate') {
            if (!$canValidate) throw new RuntimeException('La validation finale est autorisée uniquement en phase 4 avec le droit de validation.');
            if (!$isLastWorkflowCategory) throw new RuntimeException('La validation définitive sera disponible uniquement dans la dernière liste : Offre technique.');
            $freshQ = $pdo->prepare('SELECT i.id,i.item_code,i.item_label,i.is_required,i.attachment_required,c.category_code,e.status,e.is_required_override,e.attachment_required_override,e.attachment_path
                FROM market_checklist_items i INNER JOIN market_checklist_categories c ON c.id=i.category_id
                LEFT JOIN market_checklist_entries e ON e.item_id=i.id AND e.checklist_id=?
                WHERE i.is_active=1 AND c.is_active=1 ORDER BY c.sort_order,i.sort_order');
            $freshQ->execute([$checklistId]);
            $errors=[];
            foreach ($freshQ->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($row['category_code']==='AFTER_AWARD') continue;
                $isTools = strtoupper((string)$row['category_code']) === 'TOOLS';
                // Tous les éléments du workflow sont obligatoires, quels que soient les anciens réglages.
                $required = 1;
                $attachmentRequired = $isTools ? 0 : ($row['attachment_required_override'] === null ? (int)$row['attachment_required'] : (int)$row['attachment_required_override']);
                $status = (string)($row['status'] ?? 'TO_CHECK');
                if ($status !== 'COMPLIANT') $errors[]=$row['item_code'].' — '.$row['item_label'].' : case obligatoire à cocher (Conforme)';
                if ($required && $attachmentRequired && empty($row['attachment_path'])) $errors[]=$row['item_code'].' — justificatif obligatoire manquant';
            }
            if ($errors) throw new RuntimeException('Validation impossible : '.implode('; ',$errors));
            $pdo->prepare('UPDATE market_checklists SET is_validated=1,validated_by=?,validated_at=NOW() WHERE id=?')->execute([$userId,$checklistId]);
            $pdo->prepare('INSERT INTO market_checklist_history (checklist_id,event_type,event_details,changed_by) VALUES (?,?,?,?)')
                ->execute([$checklistId,'VALIDATED','Validation finale de la Check-list.',$userId]);
        }
        $pdo->commit();
        header('Location: market_checklist.php?market_id='.$marketId.'&company='.$detailCompanyId.'&step='.rawurlencode($currentCategoryCode).'&saved=1'); exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        foreach ($uploadedFiles as $uploadedFile) {
            if (is_file($uploadedFile)) @unlink($uploadedFile);
        }
        $flash = $e->getMessage();
        $entriesQuery->execute([$checklistId]); $entries=[];
        foreach ($entriesQuery->fetchAll(PDO::FETCH_ASSOC) as $entry) $entries[(int)$entry['item_id']]=$entry;
        $checklistQuery->execute([$marketId,$detailCompanyId]); $checklist=$checklistQuery->fetch(PDO::FETCH_ASSOC);
    }
}
if (isset($_GET['saved'])) $flash='Enregistrement effectué.';
if (isset($_GET['reopened'])) $flash='Check-list réouverte. L’ancienne validation reste dans l’historique.';

// La navigation entre les six catégories est libre : aucune redirection automatique
// ne renvoie l'utilisateur vers la première catégorie incomplète.

$historyQ = $pdo->prepare('SELECT h.event_type,h.event_details,h.changed_at,u.full_name FROM market_checklist_history h LEFT JOIN users u ON u.id=h.changed_by WHERE h.checklist_id=? ORDER BY h.changed_at DESC,h.id DESC');
$historyQ->execute([$checklistId]);
$history = $historyQ->fetchAll(PDO::FETCH_ASSOC);
$companyQuery=$pdo->prepare('SELECT name FROM companies WHERE id=?'); $companyQuery->execute([$detailCompanyId]); $companyName=(string)$companyQuery->fetchColumn();
?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Check-list — ERP Marchés</title><link rel="stylesheet" href="assets/css/app.css">
<style>
.check-page{max-width:1450px;margin:auto;padding:26px}.check-card{background:#fff;border:1px solid #e4e9f0;border-radius:12px;padding:20px;margin-bottom:18px}.check-top{display:flex;justify-content:space-between;gap:14px;align-items:center;flex-wrap:wrap}.check-btn{display:inline-block;border:0;border-radius:7px;padding:10px 14px;background:#e87524;color:white;text-decoration:none;font-weight:700;cursor:pointer}.check-btn.dark{background:#26364e}.check-btn.light{background:#edf1f6;color:#26364e}.check-download{display:inline-flex;align-items:center;gap:5px;padding:6px 9px;border-radius:6px;background:#26364e;color:#fff;text-decoration:none;font-size:12px;font-weight:700;white-space:nowrap}.check-download:hover{background:#e87524;color:#fff}.check-file-circle{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:50%;background:#26364e;color:#fff;font-size:20px;line-height:1;font-weight:500;cursor:pointer;vertical-align:middle}.check-file-circle:hover{background:#e87524}.check-file-circle:has(input:disabled){opacity:.45;cursor:not-allowed}.check-file-input{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important}.check-flash{padding:12px;background:#fff4e8;border-radius:8px;margin:14px 0;color:#77420d}.check-category{margin:18px 0 8px;color:#17243a}.check-table{width:100%;border-collapse:collapse}.check-table th,.check-table td{padding:10px;border-bottom:1px solid #edf0f4;text-align:left;vertical-align:top}.check-table th{background:#f7f9fc;color:#66748a;font-size:12px}.check-center{text-align:center!important;vertical-align:middle!important}.check-center>input[type=checkbox],.check-toggle input{width:19px!important;height:19px;accent-color:#e87524;cursor:pointer}.check-toggle{display:inline-flex;align-items:center;gap:7px;white-space:nowrap;font-size:13px}.check-table input,.check-table select,.check-table textarea{width:100%;box-sizing:border-box;padding:8px;border:1px solid #d8dee8;border-radius:6px}.check-table textarea{min-height:55px}.check-muted{color:#718096;font-size:13px}.check-fixed-x{display:inline-block;font-weight:800;color:#26364e;text-align:center;min-width:18px}.check-tools-field{display:flex;flex-direction:column;gap:7px}.check-history{display:grid;gap:8px}.check-history div{padding:10px;background:#f7f9fc;border-radius:7px;font-size:13px}@media(max-width:850px){.check-table{min-width:900px}.check-table-wrap{overflow:auto}}
</style></head><body><div class="app-shell"><aside class="sidebar"><a class="brand" href="index.php"><span class="brand-mark">⌂</span><span><strong>ERP <em>Marchés</em></strong><small>GROUPE · 3 SOCIÉTÉS</small></span></a><div class="sidebar-caption"><span>MENUS MÉTIERS</span><small>V1</small></div><?php erp_render_sidebar_nav('marches'); ?></aside><div class="workspace"><header class="page-header"><div class="heading-row"><div><h1>Check-list du marché</h1><div class="breadcrumb">Marchés publics / <?= e($companyName) ?> / <?= e((string)($market['internal_reference'] ?: 'Marché '.$marketId)) ?></div></div><span class="status-pill"><i></i> <?= e((string)$market['phase_label']) ?></span></div><div class="toolbar"><a class="toolbar-button dark" href="markets.php?view=<?= $marketId ?><?= $isAllCompaniesView?'&company='.$detailCompanyId:'' ?>">Retour à la fiche</a><a class="logout-button" href="logout.php">Déconnexion</a></div></header><main class="check-page">
<div class="check-card check-top"><div><h2 style="margin:0 0 6px">Check-list unique — <?= e((string)($market['internal_reference'] ?: 'Marché '.$marketId)) ?></h2><div class="check-muted"><?= e((string)$market['object']) ?> · <?= e($companyName) ?></div></div><div><?php if ((int)$checklist['is_validated']===1): ?><strong style="color:#16845b">Validée — verrouillée</strong><?php else: ?><strong style="color:#b45309">En cours</strong><?php endif; ?></div></div>
<?php if($flash): ?><div class="check-flash"><?= e($flash) ?></div><?php endif; ?>
<?php if((int)$checklist['is_validated']===1): ?><div class="check-card"><p>Cette Check-list est verrouillée depuis sa validation. Toute réouverture exige le droit dédié et un motif obligatoire.</p><?php if($canReopen): ?><form method="post"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reopen"><input type="hidden" name="market_id" value="<?= $marketId ?>"><input type="hidden" name="company_id" value="<?= $detailCompanyId ?>"><label>Motif de réouverture</label><textarea name="reopen_reason" required maxlength="1000" style="display:block;width:100%;min-height:75px;margin:8px 0"></textarea><button class="check-btn dark" type="submit">Réouvrir la Check-list</button></form><?php endif; ?></div><?php endif; ?>
<?php if ($workflowCategories && $currentCategory): ?><div class="check-card"><strong>Progression de la Check-list</strong><div class="check-muted">Liste <?= $currentCategoryIndex + 1 ?> sur <?= count($workflowCategories) ?> · <?= e((string)$currentCategory['category_name']) ?></div><div class="check-step-nav" style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap"><?php foreach($workflowCategories as $stepIndex=>$stepCategory): ?><a href="market_checklist.php?market_id=<?= $marketId ?>&company=<?= $detailCompanyId ?>&step=<?= rawurlencode((string)$stepCategory['category_code']) ?>" aria-current="<?= $stepIndex===$currentCategoryIndex?'step':'false' ?>" style="display:inline-flex;align-items:center;padding:9px 12px;border-radius:7px;text-decoration:none;font-size:13px;font-weight:700;border:1px solid <?= $stepIndex===$currentCategoryIndex?'#e87524':'#d8dee8' ?>;background:<?= $stepIndex===$currentCategoryIndex?'#e87524':'#fff' ?>;color:<?= $stepIndex===$currentCategoryIndex?'#fff':'#26364e' ?>"><?= $stepIndex+1 ?>. <?= e((string)$stepCategory['category_name']) ?></a><?php endforeach; ?></div></div><?php endif; ?>
<form method="post" enctype="multipart/form-data"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="market_id" value="<?= $marketId ?>"><input type="hidden" name="company_id" value="<?= $detailCompanyId ?>"><input type="hidden" name="current_category" value="<?= e($currentCategoryCode) ?>">
<?php foreach(($currentCategory ? [$currentCategory] : []) as $category): $catItems=array_values(array_filter($items,static fn($i)=>(int)$i['category_id']===(int)$category['id'])); ?><section class="check-card"><h3 class="check-category"><?= e($category['category_name']) ?><?php if($category['category_code']==='AFTER_AWARD'): ?> <span class="check-muted">(ne bloque pas la validation initiale)</span><?php endif; ?></h3><?php if(!$catItems): ?><p class="check-muted">Aucun élément configuré dans cette catégorie pour le moment.</p><?php else: ?><div class="check-table-wrap"><table class="check-table"><thead><tr><th style="width:23%">Élément</th><th style="width:15%">Statut</th><th style="width:12%">Obligatoire</th><th style="width:14%">Justificatif requis</th><th style="width:20%">Observation</th><th style="width:16%">Pièce jointe</th></tr></thead><tbody><?php foreach($catItems as $item): $iid=(int)$item['id']; $entry=$entries[$iid]??[]; $status=(string)($entry['status']??'TO_CHECK'); $required=1; $attRequired=($entry['attachment_required_override']??null)===null?(int)$item['attachment_required']:(int)$entry['attachment_required_override']; ?><tr><td><strong><?= e((string)$item['item_code']) ?></strong> — <?= e((string)$item['item_label']) ?></td><td class="check-center"><input type="hidden" name="items[<?= $iid ?>][status]" value="TO_CHECK"><input type="checkbox" name="items[<?= $iid ?>][status]" value="COMPLIANT" <?= $status==='COMPLIANT'?'checked':'' ?> <?= (!$canEdit||(int)$checklist['is_validated']===1)?'disabled':'' ?> aria-label="Statut conforme"></td>
<td class="check-center"><span class="check-fixed-x">X</span></td>
<td class="check-center"><span class="check-fixed-x">X</span></td>
<td class="check-center"><span class="check-fixed-x">X</span></td>
<td class="check-center"><?php if(!empty($entry['attachment_path']) && !empty($entry['id'])): ?><a class="check-download" href="market_checklist.php?market_id=<?= $marketId ?>&company=<?= $detailCompanyId ?>&download=<?= (int)$entry['id'] ?>" title="Télécharger le justificatif" aria-label="Télécharger le fichier">&#8595; Télécharger</a><div class="check-muted" style="margin-top:5px;word-break:break-word"><?= e((string)($entry['attachment_original_name'] ?? 'Fichier joint')) ?></div><?php endif; ?><?php if (strtolower(trim((string)$category['category_name'])) !== 'outils'): ?><label class="check-file-circle" title="Joindre un fichier" aria-label="Joindre un fichier">＋<input class="check-file-input" type="file" name="attachments[<?= $iid ?>]" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" <?= (!$canEdit||(int)$checklist['is_validated']===1)?'disabled':'' ?>></label><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section><?php endforeach; ?>
<?php if($canEdit && (int)$checklist['is_validated']!==1): ?><div class="check-card"><button class="check-btn light" type="submit" name="action" value="save">Enregistrer</button> <?php if(!$isLastWorkflowCategory): ?><button class="check-btn dark" type="submit" name="action" value="next">Check-list <?= e((string)$workflowCategories[$currentCategoryIndex+1]['category_name']) ?> &rarr;</button><?php elseif($canValidate): ?><button class="check-btn dark" type="submit" name="action" value="validate" onclick="return confirm('Confirmer la validation définitive ? La Check-list sera verrouillée.');">Valider définitivement la Check-list</button><?php endif; ?></div><?php endif; ?></form>
<section class="check-card"><h3>Historique de la Check-list</h3><div class="check-history"><?php foreach($history as $h): ?><div><strong><?= e((string)$h['event_type']) ?></strong> — <?= e((string)($h['full_name']??'Utilisateur')) ?> · <?= e((string)$h['changed_at']) ?><br><?= e((string)$h['event_details']) ?></div><?php endforeach; ?></div></section>
</main></div></div></body></html>