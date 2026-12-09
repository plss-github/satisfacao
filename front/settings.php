<?php

use GlpiPlugin\Satisfacao\Menu;
use GlpiPlugin\Satisfacao\SurveySettings;

Session::checkRight('config', UPDATE);

$entities_id = (int) $_SESSION['glpiactive_entity'];

if (isset($_POST['save'])) {
    // Html::select() com 'multiple' sempre manda um campo hidden extra
    // (mesmo nome, sem "[]") com valor "" — garante que o campo exista no
    // POST mesmo com nenhuma opção marcada. Quando nada é marcado, é só
    // essa string vazia que chega; por isso normalizamos pra array aqui.
    $to_id_array = static fn($value): array => is_array($value) ? $value : [];

    SurveySettings::saveForEntity(
        $entities_id,
        $_POST['header_message'] ?? null,
        $_POST['thankyou_message'] ?? null,
        $to_id_array($_POST['excluded_requesttypes'] ?? []),
        $to_id_array($_POST['excluded_categories'] ?? []),
        $to_id_array($_POST['excluded_users'] ?? []),
        $to_id_array($_POST['excluded_groups'] ?? []),
        $to_id_array($_POST['excluded_solutiontypes'] ?? []),
        max(0, (int) ($_POST['validity_days'] ?? 0))
    );
    Session::addMessageAfterRedirect(__('Mensagens salvas.', 'satisfacao'));
    Html::redirect(PLUGIN_SATISFACAO_WEBDIR . '/front/settings.php');
}

Html::header(SurveySettings::getTypeName(2), PLUGIN_SATISFACAO_WEBDIR . '/front/settings.php', 'admin', Menu::class);

Menu::renderSubNav('settings');

SurveySettings::showMessagesForm($entities_id);

Html::footer();
