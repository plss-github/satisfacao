<?php

namespace GlpiPlugin\Satisfacao;

use CommonDBTM;
use CommonITILActor;
use CommonITILValidation;
use Group_Ticket;
use ITILSolution;
use Session;
use Ticket;
use Ticket_User;

/**
 * Mensagens de cabeçalho/agradecimento e critérios de exclusão de disparo
 * da pesquisa, por entidade. Uma linha por entidade (chave única em
 * `entities_id`); se não existir linha para a entidade, o comportamento é
 * "sem mensagem configurada" e "nenhuma exclusão".
 */
class SurveySettings extends CommonDBTM
{
    public static $rightname = 'config';

    public static function getTypeName($nb = 0)
    {
        return _n('Configuração da pesquisa', 'Configurações da pesquisa', $nb, 'satisfacao');
    }

    /**
     * O direito "config" do GLPI só define os bits READ/UPDATE — ver
     * mesma observação em Question::canCreate().
     */
    public static function canCreate(): bool
    {
        return Session::haveRight('config', UPDATE);
    }

    public static function canView(): bool
    {
        return Session::haveRight('config', READ);
    }

    public static function canUpdate(): bool
    {
        return Session::haveRight('config', UPDATE);
    }

    public static function canPurge(): bool
    {
        return Session::haveRight('config', UPDATE);
    }

    /**
     * Busca a configuração de uma entidade. Retorna uma instância nova
     * (não salva, `isNewItem() === true`) se a entidade ainda não tem
     * mensagens configuradas.
     *
     * @param integer $entities_id
     *
     * @return self
     */
    public static function getForEntity(int $entities_id): self
    {
        // Cache por requisição: a lista de pesquisas consulta a validade
        // uma vez por linha exibida.
        if (!array_key_exists($entities_id, self::$cache_by_entity)) {
            $settings = new self();
            if (!$settings->getFromDBByCrit(['entities_id' => $entities_id])) {
                $settings->getEmpty();
                $settings->fields['entities_id'] = $entities_id;
            }
            self::$cache_by_entity[$entities_id] = $settings->fields;
        }

        $settings = new self();
        $settings->fields = self::$cache_by_entity[$entities_id];
        return $settings;
    }

    /** @var array<int, array> entities_id => campos da configuração */
    private static array $cache_by_entity = [];

    public function post_addItem()
    {
        unset(self::$cache_by_entity[(int) ($this->fields['entities_id'] ?? 0)]);
    }

    public function post_updateItem($history = true)
    {
        unset(self::$cache_by_entity[(int) ($this->fields['entities_id'] ?? 0)]);
    }

    /**
     * Salva (cria ou atualiza) as mensagens e os critérios de exclusão de
     * uma entidade.
     *
     * @param integer     $entities_id
     * @param string|null $header_message
     * @param string|null $thankyou_message
     * @param int[]       $excluded_requesttypes IDs de RequestType (origem da requisição) a excluir.
     * @param int[]       $excluded_categories   IDs de ITILCategory a excluir.
     * @param int[]       $excluded_users        IDs de usuário (solicitante) a excluir.
     * @param int[]       $excluded_groups       IDs de grupo (solicitante) a excluir.
     * @param int[]       $excluded_solutiontypes IDs de SolutionType (tipo da solução do chamado) a excluir.
     * @param integer     $validity_days         Quantidade de dias que a pesquisa fica disponível
     *                                            para resposta a partir do fechamento do chamado
     *                                            (`date_begin`). 0 = sem prazo (nunca expira).
     *
     * @return void
     */
    public static function saveForEntity(
        int $entities_id,
        ?string $header_message,
        ?string $thankyou_message,
        array $excluded_requesttypes = [],
        array $excluded_categories = [],
        array $excluded_users = [],
        array $excluded_groups = [],
        array $excluded_solutiontypes = [],
        int $validity_days = 0
    ): void {
        $header_message   = ($header_message !== null && trim($header_message) !== '') ? $header_message : null;
        $thankyou_message = ($thankyou_message !== null && trim($thankyou_message) !== '') ? $thankyou_message : null;

        $input = [
            'header_message'        => $header_message,
            'thankyou_message'      => $thankyou_message,
            'excluded_requesttypes' => self::encodeIdList($excluded_requesttypes),
            'excluded_categories'   => self::encodeIdList($excluded_categories),
            'excluded_users'        => self::encodeIdList($excluded_users),
            'excluded_groups'       => self::encodeIdList($excluded_groups),
            'excluded_solutiontypes' => self::encodeIdList($excluded_solutiontypes),
            'validity_days'         => max(0, $validity_days),
        ];

        $settings = new self();
        $existing_id = null;
        if ($settings->getFromDBByCrit(['entities_id' => $entities_id])) {
            $existing_id = $settings->getID();
        }

        if ($existing_id !== null) {
            $input['id'] = $existing_id;
            $settings->update($input);
        } else {
            $input['entities_id'] = $entities_id;
            $settings->add($input);
        }
    }

    /**
     * Converte uma lista de IDs em JSON para gravar no banco (null se
     * vazia, pra manter a coluna limpa quando não há exclusão).
     *
     * @param int[] $ids
     *
     * @return string|null
     */
    private static function encodeIdList(array $ids): ?string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        return !empty($ids) ? json_encode($ids) : null;
    }

    /**
     * Decodifica uma coluna de exclusão (JSON) em array de IDs.
     *
     * @param string|null $json
     *
     * @return int[]
     */
    private static function decodeIdList(?string $json): array
    {
        if (empty($json)) {
            return [];
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? array_map('intval', $decoded) : [];
    }

    /**
     * Lista de IDs excluídos de cada critério, já decodificada, pronta
     * pra alimentar os multi-selects do formulário de configurações.
     *
     * @return array{requesttypes: int[], categories: int[], users: int[], groups: int[], solutiontypes: int[]}
     */
    /**
     * Quantidade de dias que a pesquisa fica disponível para resposta a
     * partir do fechamento do chamado. 0 = sem prazo (nunca expira),
     * comportamento igual ao de antes dessa funcionalidade existir.
     *
     * @return integer
     */
    public function getValidityDays(): int
    {
        return max(0, (int) ($this->fields['validity_days'] ?? 0));
    }

    public function getExclusions(): array
    {
        return [
            'requesttypes' => self::decodeIdList($this->fields['excluded_requesttypes'] ?? null),
            'categories'   => self::decodeIdList($this->fields['excluded_categories'] ?? null),
            'users'        => self::decodeIdList($this->fields['excluded_users'] ?? null),
            'groups'       => self::decodeIdList($this->fields['excluded_groups'] ?? null),
            'solutiontypes' => self::decodeIdList($this->fields['excluded_solutiontypes'] ?? null),
        ];
    }

    /**
     * Verifica se a pesquisa NÃO deve ser gerada para este chamado, de
     * acordo com os critérios de exclusão configurados na entidade dele
     * (origem da requisição, categoria, solicitante ou grupo do
     * solicitante ou tipo de solução — ex.: chamados abertos por ferramentas de
     * monitoramento/integrações). Sem configuração pra entidade, nada é
     * excluído.
     *
     * @param Ticket $ticket
     *
     * @return boolean
     */
    public static function ticketIsExcluded(Ticket $ticket): bool
    {
        // Regra fixa (independe de configuração da entidade): chamado com
        // aprovação recusada é fechado automaticamente, sem ter passado
        // por atendimento — não faz sentido pesquisar satisfação.
        if ((int) ($ticket->fields['global_validation'] ?? 0) === CommonITILValidation::REFUSED) {
            return true;
        }

        $settings = self::getForEntity((int) $ticket->fields['entities_id']);
        if ($settings->isNewItem()) {
            return false;
        }

        $exclusions = $settings->getExclusions();

        if (
            !empty($exclusions['requesttypes'])
            && in_array((int) $ticket->fields['requesttypes_id'], $exclusions['requesttypes'], true)
        ) {
            return true;
        }

        if (
            !empty($exclusions['categories'])
            && in_array((int) $ticket->fields['itilcategories_id'], $exclusions['categories'], true)
        ) {
            return true;
        }

        if (!empty($exclusions['solutiontypes'])) {
            // Tipo da solução mais recente do chamado (ex.: "Cancelado").
            $solution = (new ITILSolution())->find(
                ['itemtype' => Ticket::class, 'items_id' => $ticket->getID()],
                ['id DESC'],
                1
            );
            $solution = reset($solution);
            if (
                $solution !== false
                && in_array((int) $solution['solutiontypes_id'], $exclusions['solutiontypes'], true)
            ) {
                return true;
            }
        }

        if (!empty($exclusions['users'])) {
            $requester_ids = array_column(
                (new Ticket_User())->find([
                    'tickets_id' => $ticket->getID(),
                    'type'       => CommonITILActor::REQUESTER,
                ]),
                'users_id'
            );
            if (array_intersect($exclusions['users'], array_map('intval', $requester_ids))) {
                return true;
            }
        }

        if (!empty($exclusions['groups'])) {
            $requester_group_ids = array_column(
                (new Group_Ticket())->find([
                    'tickets_id' => $ticket->getID(),
                    'type'       => CommonITILActor::REQUESTER,
                ]),
                'groups_id'
            );
            if (array_intersect($exclusions['groups'], array_map('intval', $requester_group_ids))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Exibe o formulário de mensagens, prazo de validade e critérios de
     * exclusão da entidade informada (`front/settings.php` só trata o POST
     * e chama este método).
     *
     * @param integer $entities_id
     *
     * @return void
     */
    public static function showMessagesForm(int $entities_id): void
    {
    $settings = SurveySettings::getForEntity($entities_id);

    echo '<div class="alert alert-info d-flex align-items-center mb-3">';
    echo '<i class="ti ti-building fs-2 me-2"></i>';
    echo sprintf(
        __('Mensagens da entidade atual: %s. Para configurar outra entidade, troque a entidade ativa (seletor no topo da página) e volte aqui.', 'satisfacao'),
        '<strong>' . htmlescape(\Dropdown::getDropdownName('glpi_entities', $entities_id)) . '</strong>'
    );
    echo '</div>';

    echo '<form method="post" action="' . PLUGIN_SATISFACAO_WEBDIR . '/front/settings.php">';
    echo \Html::hidden('_glpi_csrf_token', ['value' => \Session::getNewCSRFToken()]);

    echo '<div class="card mb-4">';
    echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-message-2 me-2"></i>'
        . __('Mensagens da pesquisa', 'satisfacao') . '</h3></div>';
    echo '<div class="card-body">';
    echo '<table class="tab_cadre_fixe">';

    echo '<tr class="tab_bg_1">';
    echo '<td style="width: 25%">' . __('Mensagem de cabeçalho', 'satisfacao')
        . Menu::helpIcon(__('Aparece no topo da pesquisa, antes das perguntas. Deixe em branco pra não mostrar nada.', 'satisfacao'))
        . '</td>';
    echo '<td>';
    echo '<textarea name="header_message" rows="3" style="width:100%" placeholder="' . __('Ex: Sua opinião é muito importante para melhorarmos nosso atendimento.', 'satisfacao') . '">'
        . htmlescape((string) ($settings->fields['header_message'] ?? ''))
        . '</textarea>';
    echo '</td>';
    echo '</tr>';

    echo '<tr class="tab_bg_1">';
    echo '<td>' . __('Mensagem de agradecimento', 'satisfacao')
        . Menu::helpIcon(__('Aparece depois que a pessoa responde a pesquisa. Deixe em branco pra usar a mensagem padrão ("Respondida em ...").', 'satisfacao'))
        . '</td>';
    echo '<td>';
    echo '<textarea name="thankyou_message" rows="3" style="width:100%" placeholder="' . __('Ex: Obrigado por avaliar nosso atendimento!', 'satisfacao') . '">'
        . htmlescape((string) ($settings->fields['thankyou_message'] ?? ''))
        . '</textarea>';
    echo '</td>';
    echo '</tr>';

    echo '</table>';
    echo '</div>'; // card-body
    echo '</div>'; // card

    echo '<div class="card mb-4">';
    echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-hourglass me-2"></i>'
        . __('Prazo de validade', 'satisfacao') . '</h3></div>';
    echo '<div class="card-body">';
    echo '<table class="tab_cadre_fixe">';

    echo '<tr class="tab_bg_1">';
    echo '<td style="width: 25%">' . __('Quantidade de dias disponível para resposta', 'satisfacao')
        . Menu::helpIcon(__('Quantidade de dias, a partir do fechamento do chamado, em que a pesquisa fica disponível para o solicitante responder. Depois desse prazo, a pesquisa passa a exibir uma mensagem de expirada e não pode mais ser respondida. Deixe em 0 para não expirar.', 'satisfacao'))
        . '</td>';
    echo '<td>';
    \Dropdown::showNumber('validity_days', [
        'value' => (int) ($settings->fields['validity_days'] ?? 0),
        'min'   => 0,
        'max'   => 3650,
        'step'  => 1,
    ]);
    echo '</td>';
    echo '</tr>';

    echo '</table>';
    echo '</div>'; // card-body
    echo '</div>'; // card

    $exclusions = $settings->getExclusions();

    echo '<div class="card mb-4">';
    echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-filter-off me-2"></i>'
        . __('Não gerar pesquisa quando', 'satisfacao')
        . Menu::helpIcon(__('Chamados que atendam a qualquer um dos critérios abaixo não recebem pesquisa de satisfação. Útil para chamados abertos por ferramentas de monitoramento/integrações. Deixe em branco pra não excluir nada.', 'satisfacao'))
        . '</h3></div>';
    echo '<div class="card-body">';
    echo '<table class="tab_cadre_fixe">';

    echo '<tr class="tab_bg_1">';
    echo '<td style="width: 25%">' . __('Origem da requisição', 'satisfacao') . '</td>';
    echo '<td>';
    \RequestType::dropdown([
        'name'     => 'excluded_requesttypes[]',
        'multiple' => true,
        // Multi-select por \Dropdown::show(): valores iniciais vão em 'value'
        // (singular), não 'values' — o próprio core sobrescreve 'values' a
        // partir de 'value' no modo multiple.
        'value'    => $exclusions['requesttypes'],
        'width'    => '100%',
    ]);
    echo '</td>';
    echo '</tr>';

    echo '<tr class="tab_bg_1">';
    echo '<td>' . __('Categoria do chamado', 'satisfacao') . '</td>';
    echo '<td>';
    \ITILCategory::dropdown([
        'name'     => 'excluded_categories[]',
        'multiple' => true,
        'value'    => $exclusions['categories'],
        'width'    => '100%',
        'entity'   => $entities_id,
    ]);
    echo '</td>';
    echo '</tr>';

    echo '<tr class="tab_bg_1">';
    echo '<td>' . __('Solicitante', 'satisfacao')
        . Menu::helpIcon(__('Ex: conta técnica usada por uma ferramenta de monitoramento pra abrir chamados automaticamente.', 'satisfacao'))
        . '</td>';
    echo '<td>';
    \User::dropdown([
        'name'     => 'excluded_users[]',
        'multiple' => true,
        'value'    => $exclusions['users'],
        'width'    => '100%',
        'right'    => 'all',
    ]);
    echo '</td>';
    echo '</tr>';

    echo '<tr class="tab_bg_1">';
    echo '<td>' . __('Grupo do solicitante', 'satisfacao') . '</td>';
    echo '<td>';
    \Group::dropdown([
        'name'     => 'excluded_groups[]',
        'multiple' => true,
        'value'    => $exclusions['groups'],
        'width'    => '100%',
    ]);
    echo '</td>';
    echo '</tr>';

    echo '<tr class="tab_bg_1">';
    echo '<td>' . __('Tipo de solução', 'satisfacao')
        . Menu::helpIcon(__('Ex: um tipo de solução "Cancelado" para chamados encerrados sem atendimento efetivo.', 'satisfacao'))
        . '</td>';
    echo '<td>';
    \SolutionType::dropdown([
        'name'     => 'excluded_solutiontypes[]',
        'multiple' => true,
        'value'    => $exclusions['solutiontypes'],
        'width'    => '100%',
    ]);
    echo '</td>';
    echo '</tr>';

    echo '</table>';
    echo '</div>'; // card-body
    echo '</div>'; // card

    echo '<div class="mb-3">';
    echo \Html::submit(__('Salvar', 'satisfacao'), ['name' => 'save']);
    echo '</div>';
    echo '</form>';
    }
}
