<?php

use GlpiPlugin\Satisfacao\Menu;
use GlpiPlugin\Satisfacao\Question;

Session::checkRight('config', UPDATE);

$question = new Question();

if (isset($_POST['add'])) {
    $question->check(-1, CREATE, $_POST);
    $newID = (int) $question->add($_POST);
    Html::redirect($question->getFormURL() . '?id=' . $newID);
} else if (isset($_POST['update'])) {
    $question->check((int) ($_POST['id'] ?? 0), UPDATE);
    $question->update($_POST);
    Html::redirect($question->getFormURL() . '?id=' . (int) $_POST['id']);
} else if (isset($_POST['purge'])) {
    $question->check((int) ($_POST['id'] ?? 0), PURGE);
    $question->delete($_POST, 1);
    Html::redirect(PLUGIN_SATISFACAO_WEBDIR . '/front/question.php');
} else {
    Html::header(Question::getTypeName(1), PLUGIN_SATISFACAO_WEBDIR . '/front/question.form.php', 'admin', Menu::class);
    Menu::renderSubNav('question');
    $id = (int) ($_GET['id'] ?? -1);
    $question->showForm($id);
    Html::footer();
}
