<?php
/**
 * The document head of the connector test tools (ui/tests/*-test.php, ui/core/tests/*.php), which the Slim pages open in a
 * dialog (R13d; it replaced ui/tmpl/head.html when the classic shell went). No menu: the body keeps only the 10px edge of
 * page-shell.css. Set $TITLE before including; $BODY_CLASS adds body classes; ui/tmpl/footer.html closes the page.
 *
 * Include-only: .htaccess does not serve ui/tmpl/.
 */
if (!isset($webRoot)) {
    $toolUiPos = strpos(strval($_SERVER['SCRIPT_NAME'] ?? ''), '/ui/');
    $webRoot = $toolUiPos === false ? '' : rtrim(substr(strval($_SERVER['SCRIPT_NAME']), 0, $toolUiPos), '/');
}
$toolTitle = trim((string) ($TITLE ?? ''));
$toolTitle = $toolTitle === '' ? 'SYNTH' : (preg_match('/^SYNTH\b/i', $toolTitle) ? $toolTitle : 'SYNTH - ' . $toolTitle);
$toolBodyClasses = array_values(array_unique(array_filter(array_merge(['synth-ui', 'synth-embedded'],
    preg_split('/\s+/', trim((string) ($BODY_CLASS ?? ''))) ?: []))));
$toolRoot = htmlspecialchars($webRoot, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo htmlspecialchars($toolTitle, ENT_QUOTES, 'UTF-8'); ?></title>
<link rel="icon" type="image/x-icon" href="<?php echo $toolRoot; ?>/ui/images/favicon.ico?v=synth-1">
<link rel="stylesheet" href="<?php echo $toolRoot; ?>/ui/lib/ui/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?php echo $toolRoot; ?>/ui/assets/vendor/bootstrap-icons/bootstrap-icons.min.css">
<script src="<?php echo $toolRoot; ?>/ui/lib/ui/bootstrap/bootstrap.bundle.min.js"></script>
<link rel="stylesheet" href="<?php echo $toolRoot; ?>/ui/css/synth-theme.css">
<link rel="stylesheet" href="<?php echo $toolRoot; ?>/ui/assets/page-shell.css">
</head>
<body class="<?php echo htmlspecialchars(implode(' ', $toolBodyClasses), ENT_QUOTES, 'UTF-8'); ?>">
