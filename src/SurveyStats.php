<?php

namespace GlpiPlugin\Satisfacao;

use Glpi\Application\View\TemplateRenderer;

/**
 * Indicadores da tela de resultados (total, respondidas, taxa de resposta,
 * nota média e expiradas), restritos às entidades ativas do usuário —
 * mesmo escopo da listagem de pesquisas exibida logo abaixo.
 */
class SurveyStats
{
    /** Validade (segundos) do cache dos indicadores. */
    public const CACHE_TTL = 120;

    /**
     * @return array{total: int, answered: int, rate: float, avg_rating: ?float, expired: int}
     */
    public static function getIndicators(): array
    {
        global $GLPI_CACHE;

        $entities = $_SESSION['glpiactiveentities'] ?? [];
        sort($entities);
        $key = 'satisfacao_stats_' . md5(implode(',', $entities));

        if (isset($GLPI_CACHE)) {
            $cached = $GLPI_CACHE->get($key);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $indicators = self::compute();

        if (isset($GLPI_CACHE)) {
            $GLPI_CACHE->set($key, $indicators, self::CACHE_TTL);
        }

        return $indicators;
    }

    private static function compute(): array
    {
        global $DB;

        $restrict = getEntitiesRestrictCriteria(SurveyTicket::getTable());

        $total    = countElementsInTable(SurveyTicket::getTable(), $restrict);
        $answered = countElementsInTable(
            SurveyTicket::getTable(),
            $restrict + ['status' => SurveyTicket::STATUS_ANSWERED]
        );

        // Nota média só das respostas de perguntas do tipo "nota" das
        // pesquisas das entidades visíveis.
        $avg_rating = null;
        $iterator = $DB->request([
            'SELECT'     => ['AVG' => 'a.answer AS avg_note'],
            'FROM'       => Answer::getTable() . ' AS a',
            'INNER JOIN' => [
                Question::getTable() . ' AS q' => [
                    'ON' => ['a' => 'plugin_satisfacao_questions_id', 'q' => 'id'],
                ],
                SurveyTicket::getTable() . ' AS st' => [
                    'ON' => ['a' => 'plugin_satisfacao_tickets_id', 'st' => 'id'],
                ],
            ],
            'WHERE' => [
                'q.type' => Question::TYPE_RATING,
            ] + getEntitiesRestrictCriteria('st'),
        ]);
        foreach ($iterator as $row) {
            $avg_rating = $row['avg_note'] !== null ? (float) $row['avg_note'] : null;
        }

        $expired  = 0;
        $iterator = $DB->request([
            'SELECT'    => ['COUNT' => 'st.id AS cnt'],
            'FROM'      => SurveyTicket::getTable() . ' AS st',
            'LEFT JOIN' => [
                SurveySettings::getTable() . ' AS ss' => [
                    'ON' => ['ss' => 'entities_id', 'st' => 'entities_id'],
                ],
            ],
            'WHERE' => SurveyTicket::getExpiredCriteria() + getEntitiesRestrictCriteria('st'),
        ]);
        foreach ($iterator as $row) {
            $expired = (int) $row['cnt'];
        }

        return [
            'total'      => $total,
            'answered'   => $answered,
            'rate'       => $total > 0 ? round(($answered / $total) * 100, 1) : 0.0,
            'avg_rating' => $avg_rating !== null ? round($avg_rating, 2) : null,
            'expired'    => $expired,
        ];
    }

    /**
     * Exibe os cartões de indicadores.
     *
     * @return void
     */
    public static function showIndicators(): void
    {
        $stats = self::getIndicators();

        TemplateRenderer::getInstance()->display('@satisfacao/result_indicators.html.twig', [
            'indicators' => [
                ['icon' => 'ti-send', 'color' => 'blue', 'value' => $stats['total'], 'label' => __('Pesquisas geradas', 'satisfacao')],
                ['icon' => 'ti-checkbox', 'color' => 'green', 'value' => $stats['answered'], 'label' => __('Pesquisas respondidas', 'satisfacao')],
                ['icon' => 'ti-percentage', 'color' => 'azure', 'value' => $stats['rate'] . '%', 'label' => __('Taxa de resposta', 'satisfacao')],
                ['icon' => 'ti-star', 'color' => 'yellow', 'value' => $stats['avg_rating'] ?? '-', 'label' => __('Nota média (perguntas do tipo nota)', 'satisfacao')],
                ['icon' => 'ti-alert-triangle', 'color' => 'red', 'value' => $stats['expired'], 'label' => __('Pesquisas expiradas (sem resposta)', 'satisfacao')],
            ],
        ]);
    }
}
