<?php

use GlpiPlugin\Satisfacao\SurveyTicket;

/**
 * Indica se a tabela já tem um índice com o nome informado.
 *
 * @param string $table
 * @param string $index
 *
 * @return boolean
 */
function plugin_satisfacao_index_exists(string $table, string $index): bool
{
    global $DB;

    $result = $DB->doQuery(
        sprintf("SHOW INDEX FROM `%s` WHERE Key_name = '%s'", $table, $index)
    );

    return $result !== false && $result->num_rows > 0;
}

/**
 * Cria/atualiza as tabelas do plugin na instalação. Idempotente: serve
 * tanto pra instalação nova quanto pra atualização de uma versão anterior
 * (colunas e índices novos são adicionados via `Migration`). Falhas de SQL
 * lançam exceção (GLPI 11), tratada pelo core.
 *
 * @return boolean
 */
function plugin_satisfacao_install()
{
    global $DB;

    $migration = new Migration(PLUGIN_SATISFACAO_VERSION);

    $charset = DBConnection::getDefaultCharset();
    $collate = DBConnection::getDefaultCollation();
    $sign    = DBConnection::getDefaultPrimaryKeySignOption();

    $questions = 'glpi_plugin_satisfacao_questions';
    $surveys   = 'glpi_plugin_satisfacao_surveytickets';
    $answers   = 'glpi_plugin_satisfacao_answers';
    $settings  = 'glpi_plugin_satisfacao_surveysettings';

    if (!$DB->tableExists($questions)) {
        $DB->doQuery(
            "CREATE TABLE `{$questions}` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$sign} NOT NULL DEFAULT 0,
                `name` varchar(255) NOT NULL DEFAULT '',
                `type` varchar(20) NOT NULL DEFAULT 'text',
                `options` text DEFAULT NULL,
                `other_option_label` varchar(255) DEFAULT NULL,
                `is_mandatory` tinyint NOT NULL DEFAULT 0,
                `is_active` tinyint NOT NULL DEFAULT 1,
                `rank` int NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_active` (`is_active`),
                KEY `entities_is_active` (`entities_id`, `is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collate} ROW_FORMAT=DYNAMIC;"
        );
    } else {
        // Instalação existente de antes da opção "outros, comente".
        if (!$DB->fieldExists($questions, 'other_option_label')) {
            $migration->addField($questions, 'other_option_label', 'string', ['null' => true, 'after' => 'options']);
        }
        // Índice composto usado pelas buscas de perguntas ativas da entidade.
        if (!plugin_satisfacao_index_exists($questions, 'entities_is_active')) {
            $migration->addKey($questions, ['entities_id', 'is_active'], 'entities_is_active');
        }
    }

    if (!$DB->tableExists($surveys)) {
        $DB->doQuery(
            "CREATE TABLE `{$surveys}` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `tickets_id` int {$sign} NOT NULL,
                `entities_id` int {$sign} NOT NULL DEFAULT 0,
                `date_begin` timestamp NULL DEFAULT NULL,
                `date_answered` timestamp NULL DEFAULT NULL,
                `users_id_answered` int {$sign} NOT NULL DEFAULT 0,
                `status` tinyint NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`),
                UNIQUE KEY `tickets_id` (`tickets_id`),
                KEY `entities_id` (`entities_id`),
                KEY `status` (`status`),
                KEY `users_id_answered` (`users_id_answered`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collate} ROW_FORMAT=DYNAMIC;"
        );
    }

    if (!$DB->tableExists($answers)) {
        $DB->doQuery(
            "CREATE TABLE `{$answers}` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `plugin_satisfacao_tickets_id` int {$sign} NOT NULL,
                `plugin_satisfacao_questions_id` int {$sign} NOT NULL,
                `answer` text DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `survey_question` (`plugin_satisfacao_tickets_id`, `plugin_satisfacao_questions_id`),
                KEY `plugin_satisfacao_questions_id` (`plugin_satisfacao_questions_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collate} ROW_FORMAT=DYNAMIC;"
        );
    } elseif (!plugin_satisfacao_index_exists($answers, 'survey_question')) {
        // Versões anteriores permitiam respostas duplicadas (reenvio após
        // erro de validação, duplo clique). Mantém só a mais recente por
        // (pesquisa, pergunta) antes de criar a chave única.
        $DB->doQuery(
            "DELETE a FROM `{$answers}` a
                INNER JOIN `{$answers}` b
                    ON a.plugin_satisfacao_tickets_id = b.plugin_satisfacao_tickets_id
                   AND a.plugin_satisfacao_questions_id = b.plugin_satisfacao_questions_id
                   AND a.id < b.id"
        );
        $migration->addKey($answers, ['plugin_satisfacao_tickets_id', 'plugin_satisfacao_questions_id'], 'survey_question', 'UNIQUE');
    }

    if (!$DB->tableExists($settings)) {
        $DB->doQuery(
            "CREATE TABLE `{$settings}` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$sign} NOT NULL DEFAULT 0,
                `header_message` text DEFAULT NULL,
                `thankyou_message` text DEFAULT NULL,
                `excluded_requesttypes` text DEFAULT NULL,
                `excluded_categories` text DEFAULT NULL,
                `excluded_users` text DEFAULT NULL,
                `excluded_groups` text DEFAULT NULL,
                `excluded_solutiontypes` text DEFAULT NULL,
                `validity_days` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `entities_id` (`entities_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collate} ROW_FORMAT=DYNAMIC;"
        );
    } else {
        // Instalação existente de antes dos critérios de exclusão de
        // disparo (origem/categoria/solicitante/grupo/tipo de solução).
        foreach (['excluded_requesttypes', 'excluded_categories', 'excluded_users', 'excluded_groups', 'excluded_solutiontypes'] as $column) {
            if (!$DB->fieldExists($settings, $column)) {
                $migration->addField($settings, $column, 'text', ['null' => true]);
            }
        }

        // Instalação existente de antes do prazo de validade da pesquisa
        // (0 = sem expiração, mantém o comportamento anterior).
        if (!$DB->fieldExists($settings, 'validity_days')) {
            $migration->addField($settings, 'validity_days', 'integer', ['value' => 0]);
        }
    }

    $migration->executeMigration();

    plugin_satisfacao_install_notification();
    plugin_satisfacao_install_view();
    plugin_satisfacao_install_crontask();

    // Roda a expiração uma vez na instalação/atualização, pra já refletir
    // pesquisas vencidas na busca/relatórios sem esperar a 1ª execução do
    // cron (até 1h de atraso, ver frequência registrada acima).
    SurveyTicket::cronSatisfacaoExpire();

    return true;
}

/**
 * Registra (se ainda não existir) a ação automática que marca pesquisas
 * pendentes vencidas como expiradas. `CronTask::register()` já é
 * idempotente (não duplica em reinstalação/atualização) e o
 * desregistro na desinstalação é automático (feito pelo core quando o
 * plugin é limpo/desinstalado).
 *
 * @return void
 */
function plugin_satisfacao_install_crontask(): void
{
    \CronTask::register(
        SurveyTicket::class,
        'satisfacaoexpire',
        HOUR_TIMESTAMP,
        [
            'comment' => __('Marca como expiradas as pesquisas de satisfação vencidas.', 'satisfacao'),
            'mode'    => \CronTask::MODE_INTERNAL,
        ]
    );
}

/**
 * Cria (ou substitui) a view `glpi_plugin_satisfacao_vw_answers`, uma
 * versão "achatada" (uma linha por resposta, já com o chamado e a
 * entidade) pensada pra ferramentas de BI/relatório externas
 * consultarem direto, sem precisar conhecer o schema interno das
 * tabelas do plugin nem fazer parse manual de JSON pros tipos
 * checkbox/lista com comentário.
 *
 * @return void
 */
function plugin_satisfacao_install_view(): void
{
    global $DB;

    $to_answer = SurveyTicket::STATUS_TO_ANSWER;
    $answered  = SurveyTicket::STATUS_ANSWERED;
    $expired   = SurveyTicket::STATUS_EXPIRED;
    // Regra única de "pendente e vencida" (mesma do cron e dos indicadores).
    $overdue   = SurveyTicket::getOverdueSql('st', 'ss');

    $DB->doQuery(
        "CREATE OR REPLACE VIEW `glpi_plugin_satisfacao_vw_answers` AS
        SELECT
            st.id                    AS survey_id,
            st.tickets_id            AS tickets_id,
            t.name                   AS ticket_title,
            st.entities_id           AS entities_id,
            e.completename           AS entity_name,
            st.date_begin            AS ticket_closed_date,
            st.date_answered         AS survey_answered_date,
            st.status                AS survey_status,
            (CASE
                WHEN st.status = {$expired} THEN 'Expirada'
                WHEN {$overdue} THEN 'Expirada'
                WHEN st.status = {$to_answer} THEN 'Aguardando resposta'
                WHEN st.status = {$answered} THEN 'Respondida'
                ELSE NULL
            END)                     AS survey_status_label,
            COALESCE(ss.validity_days, 0) AS survey_validity_days,
            (CASE
                WHEN COALESCE(ss.validity_days, 0) > 0
                    THEN DATE_ADD(st.date_begin, INTERVAL COALESCE(ss.validity_days, 0) DAY)
                ELSE NULL
            END)                     AS survey_expires_at,
            (CASE
                WHEN st.status = {$expired} THEN 1
                WHEN {$overdue} THEN 1
                ELSE 0
            END)                     AS survey_is_expired,
            st.users_id_answered     AS answered_by_users_id,
            ua.name                  AS answered_by_login,
            q.id                     AS question_id,
            q.name                   AS question_name,
            q.type                   AS question_type,
            q.rank                   AS question_rank,
            a.id                     AS answer_id,
            a.answer                 AS answer_raw,
            (CASE
                WHEN q.type IN ('checkbox', 'dropdown') AND JSON_VALID(a.answer)
                    THEN COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.answer, '\$.selected')), a.answer)
                ELSE a.answer
            END)                     AS answer_value,
            (CASE
                WHEN q.type IN ('checkbox', 'dropdown') AND JSON_VALID(a.answer)
                    THEN JSON_UNQUOTE(JSON_EXTRACT(a.answer, '\$.other'))
                ELSE NULL
            END)                     AS answer_other_comment
        FROM `glpi_plugin_satisfacao_answers` a
        INNER JOIN `glpi_plugin_satisfacao_surveytickets` st ON st.id = a.plugin_satisfacao_tickets_id
        INNER JOIN `glpi_plugin_satisfacao_questions` q ON q.id = a.plugin_satisfacao_questions_id
        INNER JOIN `glpi_tickets` t ON t.id = st.tickets_id
        LEFT JOIN `glpi_entities` e ON e.id = st.entities_id
        LEFT JOIN `glpi_users` ua ON ua.id = st.users_id_answered
        LEFT JOIN `glpi_plugin_satisfacao_surveysettings` ss ON ss.entities_id = st.entities_id;"
    );
}

/**
 * Remove as tabelas do plugin na desinstalação.
 *
 * @return boolean
 */
function plugin_satisfacao_uninstall()
{
    global $DB;

    $DB->doQuery('DROP VIEW IF EXISTS `glpi_plugin_satisfacao_vw_answers`');

    foreach ([
        'glpi_plugin_satisfacao_answers',
        'glpi_plugin_satisfacao_surveytickets',
        'glpi_plugin_satisfacao_questions',
        'glpi_plugin_satisfacao_surveysettings',
    ] as $table) {
        $DB->doQuery("DROP TABLE IF EXISTS `{$table}`");
    }

    // Resíduos do core ligados aos itemtypes do plugin: colunas
    // escolhidas nas listagens, histórico e buscas salvas.
    $itemtypes = [
        \GlpiPlugin\Satisfacao\Question::class,
        \GlpiPlugin\Satisfacao\SurveySettings::class,
        \GlpiPlugin\Satisfacao\SurveyTicket::class,
        \GlpiPlugin\Satisfacao\Answer::class,
    ];

    $DB->delete('glpi_displaypreferences', ['itemtype' => $itemtypes]);
    $DB->delete('glpi_logs', ['itemtype' => $itemtypes]);

    $savedsearch_ids = [];
    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_savedsearches', 'WHERE' => ['itemtype' => $itemtypes]]) as $row) {
        $savedsearch_ids[] = (int) $row['id'];
    }
    if ($savedsearch_ids !== []) {
        foreach (['glpi_savedsearches_users', 'glpi_savedsearches_alerts'] as $table) {
            if ($DB->tableExists($table)) {
                $DB->delete($table, ['savedsearches_id' => $savedsearch_ids]);
            }
        }
        $DB->delete('glpi_savedsearches', ['id' => $savedsearch_ids]);
    }

    \CronTask::unregister('satisfacao');

    plugin_satisfacao_uninstall_notification();

    return true;
}

/**
 * Cria, se ainda não existir, a notificação padrão (evento
 * "satisfacao_survey" em Ticket) disparada quando o plugin gera uma
 * pesquisa. Idempotente: não faz nada se "nossa" notificação (identificada
 * por itemtype+event+name) já existir — evita duplicar em
 * reinstalação/update. Usa `find()` (não `getFromDBByCrit()`) de
 * propósito: um admin pode criar outras notificações pro mesmo evento
 * (ex: uma cópia apontando pro admin), e `getFromDBByCrit()` lança
 * exceção assim que há mais de uma linha batendo no critério — o que
 * quebrava a instalação/atualização do plugin nesse cenário.
 *
 * @return void
 */
function plugin_satisfacao_install_notification(): void
{
    $existing = new \Notification();
    $criteria = [
        'itemtype' => 'Ticket',
        'event'    => 'satisfacao_survey',
        'name'     => PLUGIN_SATISFACAO_NOTIFICATION_NAME,
    ];
    $rows = $existing->find($criteria);
    if (!empty($rows)) {
        $existing->getFromDB((int) reset($rows)['id']);
        // Já existe (instalação anterior) — só garante que o destinatário
        // "Solicitante" está configurado, caso essa instalação seja de
        // antes dessa correção (a notificação existia sem destinatário).
        if (countElementsInTable('glpi_notificationtargets', ['notifications_id' => $existing->getID()]) === 0) {
            (new \NotificationTarget())->add([
                'items_id'         => \Notification::AUTHOR,
                'type'             => \Notification::USER_TYPE,
                'notifications_id' => $existing->getID(),
            ]);
        }
        return;
    }

    $template = new \NotificationTemplate();
    $templates_id = $template->add([
        'name'     => PLUGIN_SATISFACAO_NOTIFICATION_NAME,
        'itemtype' => 'Ticket',
        'comment'  => __('Criado automaticamente pelo plugin Pesquisa de Satisfação.', 'satisfacao'),
    ]);
    if (!$templates_id) {
        return;
    }

    $translation = new \NotificationTemplateTranslation();
    $translation->add([
        'notificationtemplates_id' => $templates_id,
        'language'                 => '',
        'subject'                  => __('Pesquisa de satisfação disponível', 'satisfacao') . ': ##ticket.title##',
        'content_text'             => implode("\n\n", [
            '##lang.ticket.title## : ##ticket.title##',
            __('O chamado foi fechado e uma pesquisa de satisfação está disponível para resposta.', 'satisfacao'),
            __('Acesse o chamado para responder', 'satisfacao') . ': ##ticket.url##',
        ]),
        'content_html' => '<p>##lang.ticket.title## : ##ticket.title##</p>'
            . '<p>' . __('O chamado foi fechado e uma pesquisa de satisfação está disponível para resposta.', 'satisfacao') . '</p>'
            . '<p>' . __('Acesse o chamado para responder', 'satisfacao') . ': <a href="##ticket.url##">##ticket.url##</a></p>',
    ]);

    $notification = new \Notification();
    $notifications_id = $notification->add([
        'name'         => PLUGIN_SATISFACAO_NOTIFICATION_NAME,
        'entities_id'  => 0,
        'is_recursive' => 1,
        'itemtype'     => 'Ticket',
        'event'        => 'satisfacao_survey',
        'is_active'    => 1,
        'comment'      => __('Criado automaticamente pelo plugin Pesquisa de Satisfação.', 'satisfacao'),
    ]);
    if (!$notifications_id) {
        return;
    }

    $link = new \Notification_NotificationTemplate();
    $link->add([
        'notifications_id'         => $notifications_id,
        'mode'                     => 'mailing',
        'notificationtemplates_id' => $templates_id,
    ]);

    // Destinatário: o solicitante do chamado. Sem essa linha em
    // glpi_notificationtargets a notificação não tem pra quem mandar —
    // Notification::AUTHOR é o "Requester" nos objetos ITIL (é assim que
    // o core rotula esse mesmo destino na notificação nativa "satisfaction").
    $target = new \NotificationTarget();
    $target->add([
        'items_id'         => \Notification::AUTHOR,
        'type'             => \Notification::USER_TYPE,
        'notifications_id' => $notifications_id,
    ]);
}

/**
 * Remove a notificação, o template, a tradução e o vínculo criados por
 * plugin_satisfacao_install_notification().
 *
 * @return void
 */
function plugin_satisfacao_uninstall_notification(): void
{
    $notification = new \Notification();
    // Filtra também por 'name': se o admin criou outra notificação pro
    // mesmo evento (ex: uma cópia apontando pro admin), ela não deve ser
    // apagada na desinstalação — só "nossa" notificação, identificada
    // pelo nome fixo que o plugin usa.
    $criteria = [
        'itemtype' => 'Ticket',
        'event'    => 'satisfacao_survey',
        'name'     => PLUGIN_SATISFACAO_NOTIFICATION_NAME,
    ];
    foreach ($notification->find($criteria) as $row) {
        $templates_id = null;

        $link = new \Notification_NotificationTemplate();
        foreach ($link->find(['notifications_id' => $row['id']]) as $link_row) {
            $templates_id = (int) $link_row['notificationtemplates_id'];
            $link->delete(['id' => $link_row['id']], true);
        }

        $target = new \NotificationTarget();
        foreach ($target->find(['notifications_id' => $row['id']]) as $target_row) {
            $target->delete(['id' => $target_row['id']], true);
        }

        $notification->delete(['id' => $row['id']], true);

        if ($templates_id) {
            $translation = new \NotificationTemplateTranslation();
            foreach ($translation->find(['notificationtemplates_id' => $templates_id]) as $translation_row) {
                $translation->delete(['id' => $translation_row['id']], true);
            }

            $template = new \NotificationTemplate();
            $template->delete(['id' => $templates_id], true);
        }
    }
}

/**
 * Detecta o fechamento de um chamado (mudança de status para Fechado) e
 * cria a pesquisa de satisfação correspondente, se ainda não existir.
 *
 * @param \Ticket $item
 *
 * @return void
 */
function plugin_satisfacao_ticket_update(\Ticket $item)
{
    if (!array_key_exists('status', $item->oldvalues ?? [])) {
        return;
    }

    if ((int) $item->fields['status'] !== \Ticket::CLOSED) {
        return;
    }

    if ((int) $item->oldvalues['status'] === \Ticket::CLOSED) {
        return;
    }

    SurveyTicket::createForTicket($item);
}

/**
 * Adiciona a pesquisa de satisfação do chamado (se existir) como item da
 * timeline (hook `timeline_items`). O array `timeline` do parâmetro é
 * passado por referência pelo core.
 *
 * @param array $params ['item' => CommonITILObject, 'timeline' => array (por referência)]
 *
 * @return void
 */
function plugin_satisfacao_timeline_items(array $params): void
{
    $item = $params['item'];
    if (!($item instanceof \Ticket)) {
        return;
    }

    $survey = SurveyTicket::getForTicket((int) $item->getID());
    if ($survey === null) {
        return;
    }

    $answered_by = (int) ($survey->fields['users_id_answered'] ?? 0);

    $params['timeline']['GlpiPluginSatisfacaoSurveyTicket_' . $survey->getID()] = [
        'type'   => SurveyTicket::class,
        'item'   => [
            'id'                => $survey->getID(),
            'users_id'          => $answered_by > 0 ? $answered_by : null,
            'date'              => $survey->fields['date_answered'] ?: $survey->fields['date_begin'],
            'date_creation'     => $survey->fields['date_begin'],
            'timeline_position' => \CommonITILObject::TIMELINE_LEFT,
            'can_edit'          => false,
            // Lido pelo core ao montar notificações (##timelineitems.description##);
            // sem a chave, cada notificação do chamado gera um warning com backtrace no log.
            'content'           => (int) $survey->fields['status'] === SurveyTicket::STATUS_ANSWERED
                ? __('Pesquisa de satisfação respondida', 'satisfacao')
                : __('Pesquisa de satisfação disponível', 'satisfacao'),
        ],
        'object' => $survey,
    ];
}
