<?php

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Satisfacao\Answer;
use GlpiPlugin\Satisfacao\Question;
use GlpiPlugin\Satisfacao\SurveyTicket;

Session::checkLoginUser();
// O kernel do GLPI 11 já valida (e consome) o token CSRF automaticamente
// para requisições POST não-XHR antes do script ser executado
// (Glpi\Kernel\Listener\ControllerListener\CheckCsrfListener); uma
// segunda chamada a Session::checkCSRF() aqui falharia sempre, pois o
// token já teria sido removido da sessão pela checagem do kernel.

$tickets_id = (int) ($_POST['tickets_id'] ?? 0);
$survey_id  = (int) ($_POST['id'] ?? 0);

$ticket = new Ticket();
if (!$tickets_id || !$ticket->getFromDB($tickets_id) || !$ticket->can($tickets_id, READ)) {
    throw new AccessDeniedHttpException();
}

$survey = new SurveyTicket();
if (!$survey->getFromDB($survey_id) || (int) $survey->fields['tickets_id'] !== $tickets_id) {
    throw new AccessDeniedHttpException();
}

$redirect_url = $ticket->getFormURL() . '?id=' . $tickets_id;

if ((int) $survey->fields['status'] === SurveyTicket::STATUS_ANSWERED) {
    Session::addMessageAfterRedirect(__('Esta pesquisa já foi respondida.', 'satisfacao'), false, ERROR);
    Html::redirect($redirect_url);
}

if ($survey->isExpired()) {
    Session::addMessageAfterRedirect(
        __('O prazo para responder esta pesquisa expirou.', 'satisfacao'),
        false,
        ERROR
    );
    Html::redirect($redirect_url);
}

if (!$ticket->isUser(CommonITILActor::REQUESTER, Session::getLoginUserID())) {
    throw new AccessDeniedHttpException();
}

$questions = (new Question())->find([
    'entities_id' => $survey->fields['entities_id'],
    'is_active'   => 1,
]);

// Fase 1: valida e normaliza TODAS as respostas antes de gravar qualquer
// coisa — um erro numa pergunta não deixa respostas parciais no banco.
$normalized = [];
foreach ($questions as $question) {
    $result = Answer::normalize($question, $_POST);

    if ($result['error'] === Answer::ERROR_MANDATORY) {
        Session::addMessageAfterRedirect(
            sprintf(__('A pergunta "%s" é obrigatória.', 'satisfacao'), $question['name']),
            false,
            ERROR
        );
        Html::redirect($redirect_url);
    }

    if ($result['error'] === Answer::ERROR_INVALID) {
        Session::addMessageAfterRedirect(
            sprintf(__('A resposta da pergunta "%s" é inválida.', 'satisfacao'), $question['name']),
            false,
            ERROR
        );
        Html::redirect($redirect_url);
    }

    $normalized[(int) $question['id']] = $result['value'];
}

// Fase 2: grava tudo numa transação, relendo o status com lock de linha
// pra que duplo clique/abas simultâneas não respondam duas vezes.
global $DB;

$already_answered = false;
$saved            = false;

$DB->beginTransaction();
try {
    $locked = $DB->doQuery(
        'SELECT `status` FROM `' . SurveyTicket::getTable() . '` WHERE `id` = ' . (int) $survey->getID() . ' FOR UPDATE'
    )->fetch_assoc();

    if ((int) ($locked['status'] ?? 0) !== SurveyTicket::STATUS_TO_ANSWER) {
        $already_answered = true;
        $DB->rollBack();
    } else {
        $saved = true;

        foreach ($normalized as $qid => $value) {
            $answer = new Answer();
            if (!$answer->add([
                'plugin_satisfacao_tickets_id'   => $survey->getID(),
                'plugin_satisfacao_questions_id' => $qid,
                'answer'                         => $value,
            ])) {
                $saved = false;
                break;
            }
        }

        if ($saved) {
            $saved = (bool) $survey->update([
                'id'                => $survey->getID(),
                'status'            => SurveyTicket::STATUS_ANSWERED,
                'date_answered'     => date('Y-m-d H:i:s'),
                'users_id_answered' => Session::getLoginUserID(),
            ]);
        }

        if ($saved) {
            $DB->commit();
        } else {
            $DB->rollBack();
        }
    }
} catch (\Throwable $e) {
    $DB->rollBack();
    throw $e;
}

if ($already_answered) {
    Session::addMessageAfterRedirect(__('Esta pesquisa já foi respondida.', 'satisfacao'), false, ERROR);
} elseif (!$saved) {
    Session::addMessageAfterRedirect(
        __('Não foi possível salvar a resposta. Tente novamente.', 'satisfacao'),
        false,
        ERROR
    );
} else {
    Session::addMessageAfterRedirect(__('Obrigado por responder a pesquisa!', 'satisfacao'));
}
Html::redirect($redirect_url);
