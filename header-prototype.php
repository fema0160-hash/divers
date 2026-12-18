<?php
declare(strict_types=1);

/**
 * Prototype isolé de l'en-tête métier MarchéPro.
 * Page de démonstration en lecture seule : aucune donnée métier n'est créée/modifiée.
 */
require dirname(__DIR__) . '/app/helpers/bootstrap.php';

use App\Core\Auth\Auth;
use App\Core\Database\Connection;
use App\Core\MultiCompany\CompanyScope;

Auth::requireLogin();
$user = Auth::user();
$userId = (int) ($user['id'] ?? 0);
$companies = CompanyScope::accessible($userId);
$allCompanies = Connection::get()->query('SELECT id, code, name FROM companies WHERE is_active = 1 ORDER BY code')->fetchAll(PDO::FETCH_ASSOC);
$currentCompanyId = (int) (CompanyScope::currentId($userId) ?? 0);
$isAllCompaniesView = (($_SESSION['company_view'] ?? '') === 'all');

if ($isAllCompaniesView) {
    $scopeLabel = 'Toutes les sociétés';
} else {
    $currentCompany = null;
    foreach ($companies as $company) {
        if ((int) ($company['id'] ?? 0) === $currentCompanyId) {
            $currentCompany = $company;
            break;
        }
    }
    $scopeLabel = $currentCompany
        ? (string) $currentCompany['code'] . ' — ' . (string) $currentCompany['name']
        : 'Société courante';
}

$category = trim((string) ($_GET['category'] ?? 'GESTION FINANCIÈRE'));
$title = trim((string) ($_GET['title'] ?? 'Prototype de l’en-tête commun'));
$description = trim((string) ($_GET['description'] ?? 'Vérification du rendu commun avant son déploiement sur les autres pages MarchéPro.'));
$permissionLabel = trim((string) ($_GET['permission'] ?? 'Accès selon vos permissions'));
$primaryAction = trim((string) ($_GET['primary'] ?? 'Enregistrer'));
$secondaryAction = trim((string) ($_GET['secondary'] ?? 'Exporter CSV'));

$category = mb_substr($category, 0, 80);
$title = mb_substr($title, 0, 140);
$description = mb_substr($description, 0, 260);
$permissionLabel = mb_substr($permissionLabel, 0, 100);
$primaryAction = mb_substr($primaryAction, 0, 50);
$secondaryAction = mb_substr($secondaryAction, 0, 50);

$pageTitle = 'Prototype en-tête';
$headerBreadcrumbHtml = '';
$headerStatusHtml = '';
$sidebarActive = '';
$role = (string) ($user['role_name'] ?? 'Utilisateur');
$userLabel = (string) ($user['name'] ?? $user['username'] ?? 'Utilisateur');
$username = (string) ($user['username'] ?? '');
ob_start();
?>
<div class="date-chip"><?= date('d/m/Y') ?> <span><?= date('H:i') ?></span></div>
<form class="company-form" method="post" action="company.php">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="return_to" value="header-prototype.php">
    <label class="sr-only" for="company_id">Filtrer par société</label>
    <select id="company_id" name="company_id" aria-label="Filtrer par société" onchange="this.form.submit()">
        <option value="0" <?= $isAllCompaniesView ? 'selected' : '' ?>>Toutes les sociétés</option>
        <?php foreach ($allCompanies as $company): ?>
            <option value="<?= (int) $company['id'] ?>" <?= !$isAllCompaniesView && (int) $company['id'] === $currentCompanyId ? 'selected' : '' ?> <?= !in_array((int) $company['id'], array_map(static fn(array $item): int => (int) $item['id'], $companies), true) ? 'disabled' : '' ?>><?= e($company['code'] . ' — ' . $company['name']) ?></option>
        <?php endforeach; ?>
    </select>
</form>
<div class="user-chip">
    <span class="avatar"><?= e(strtoupper(substr($username !== '' ? $username : 'U', 0, 2))) ?></span>
    <span><strong><?= e($userLabel) ?></strong><small><?= e($role) ?></small></span>
</div>
<a class="logout-button" href="logout.php">Déconnexion</a>
<?php
$headerToolbarHtml = (string) ob_get_clean();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Prototype — En-tête MarchéPro</title>
    <link rel="stylesheet" href="assets/css/app.css">
    <link rel="stylesheet" href="assets/css/erp-theme.css">
    <style>
        .header-prototype-page{padding:22px 26px 36px}
        .header-prototype-eyebrow{display:inline-block;font-size:11px;font-weight:800;letter-spacing:.12em;color:#ffb02e;text-transform:uppercase}
        .header-prototype-editor{max-width:980px;margin:22px 5px;padding:20px;border:1px solid #e2e8f0;border-radius:12px;background:#fff}
        .header-prototype-editor h2{margin:0 0 14px;color:#102b50;font-size:17px}
        .header-prototype-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
        .header-prototype-fields label{display:flex;flex-direction:column;gap:5px;color:#334155;font-size:12px;font-weight:700}
        .header-prototype-fields input,.header-prototype-fields textarea{width:100%;box-sizing:border-box;padding:10px 11px;border:1px solid #cbd5e1;border-radius:7px;font:inherit;font-weight:400;color:#102b50}
        .header-prototype-fields textarea{min-height:72px;resize:vertical}
        .header-prototype-editor .editor-actions{display:flex;gap:8px;margin-top:14px;flex-wrap:wrap}
        .header-prototype-editor button{min-height:38px;padding:9px 14px;border:0;border-radius:7px;background:#f47721;color:#fff;font-weight:700;cursor:pointer}
        .header-prototype-editor a{display:inline-flex;align-items:center;padding:9px 14px;border:1px solid #cbd5e1;border-radius:7px;color:#334155;text-decoration:none;font-weight:700}
        .header-prototype-note{margin:0 5px;color:#64748b;font-size:12px}
        /* Ajustement typographique demandé : retrouver une lecture plus confortable. */
        .page-header .erp-header-page-panel .header-prototype-eyebrow{font-size:17px}
        .page-header .erp-header-page-panel h1{font-size:22px;line-height:1.3}
        .page-header .erp-header-page-panel p{font-size:13px;line-height:1.55}
        .page-header .erp-header-page-panel .erp-hero-meta span{font-size:13px}
        .page-header.erp-global-header .erp-header-page-panel .header-prototype-separator{display:block;position:absolute;left:50%;bottom:39px;transform:translateX(-50%);width:70%;height:1px;min-height:1px;margin:0;background:rgba(255,255,255,.9);opacity:1}
        .page-header.erp-global-header .erp-header-page-panel .header-prototype-footer{position:absolute;left:24px;right:24px;bottom:10px;display:flex;align-items:center;justify-content:space-between;gap:14px;color:#f1f5f9;font-size:11px;line-height:1.3}
        .page-header.erp-global-header .erp-header-page-panel .header-prototype-footer a{color:#fff;text-decoration:none}
        .page-header.erp-global-header .erp-header-page-panel .header-prototype-footer a:hover{text-decoration:underline}
        .page-header.erp-global-header .erp-header-page-panel .header-prototype-footer strong{color:#fff}
        .page-header.erp-global-header .erp-header-page-panel .header-prototype-footer-status{display:inline-flex;align-items:center;gap:8px;white-space:nowrap;color:#fff;font-weight:700;padding:6px 11px;border:1px solid rgba(255,255,255,.45);border-radius:999px;background:rgba(255,255,255,.08)}
        .page-header.erp-global-header .erp-header-page-panel .header-prototype-footer-status::before{content:"";display:inline-block;width:8px;height:8px;flex:0 0 8px;border-radius:50%;background:#22c55e;box-shadow:0 0 0 3px rgba(34,197,94,.16)}
        /* Cadre bleu du prototype : augmenter réellement sa hauteur vers le bas. */
        .page-header.erp-global-header .erp-header-page-panel{position:relative!important;min-height:170px!important;padding-top:13px!important;padding-bottom:48px!important;box-sizing:border-box!important}

        @media(max-width:620px){.header-prototype-page{padding:15px}.header-prototype-fields{grid-template-columns:1fr}}
    </style>
</head>
<body>
<div class="app-shell">
    <?php require dirname(__DIR__) . '/app/views/layout/sidebar.php'; ?>
    <div class="workspace">
        <?php require dirname(__DIR__) . '/app/views/layout/header.php'; ?>
        <main class="header-prototype-page">

            <section class="header-prototype-editor" aria-label="Personnaliser l'aperçu">
                <h2>Tester les informations variables</h2>
                <form method="get">
                    <div class="header-prototype-fields">
                        <label>Catégorie / module
                            <input name="category" maxlength="80" value="<?= e($category) ?>">
                        </label>
                        <label>Titre de la page
                            <input name="title" maxlength="140" value="<?= e($title) ?>">
                        </label>
                        <label>Description
                            <textarea name="description" maxlength="260"><?= e($description) ?></textarea>
                        </label>
                        <label>Périmètre / permissions
                            <input name="permission" maxlength="100" value="<?= e($permissionLabel) ?>">
                        </label>
                        <label>Bouton principal
                            <input name="primary" maxlength="50" value="<?= e($primaryAction) ?>">
                        </label>
                        <label>Bouton secondaire
                            <input name="secondary" maxlength="50" value="<?= e($secondaryAction) ?>">
                        </label>
                    </div>
                    <div class="editor-actions">
                        <button type="submit">Actualiser l’aperçu</button>
                        <a href="header-prototype.php">Réinitialiser</a>
                    </div>
                </form>
            </section>
            <p class="header-prototype-note">Prototype isolé : les boutons du bandeau sont visuels uniquement. Aucun enregistrement, export ou changement de donnée métier n’est exécuté.</p>
        </main>
    </div>
</div>
<script src="assets/js/sidebar-toggle.js" defer></script>
</body>
</html>
