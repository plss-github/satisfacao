<?php

use GlpiPlugin\Satisfacao\Menu;
use GlpiPlugin\Satisfacao\SurveyStats;
use GlpiPlugin\Satisfacao\SurveyTicket;

Session::checkRight('config', UPDATE);

Html::header(__('Resultados da pesquisa de satisfação', 'satisfacao'), PLUGIN_SATISFACAO_WEBDIR . '/front/result.php', 'admin', Menu::class);

Menu::renderSubNav('result');

SurveyStats::showIndicators();

echo '<h3 class="mb-2"><i class="ti ti-list-details me-2"></i>' . __('Chamados pesquisados', 'satisfacao') . '</h3>';

Search::show(SurveyTicket::class);

Html::footer();
