<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Regulamento de Gestão do Veículo Ligeiro ao Serviço Externo</title>
    <style>
        @font-face {
            font-family: 'Droid Sans Fallback';
            font-style: normal;
            font-weight: normal;
            src: url('{{ resource_path('fonts/DroidSansFallbackFull.ttf') }}') format('truetype');
        }
        @font-face {
            font-family: 'Droid Sans Fallback';
            font-style: normal;
            font-weight: bold;
            src: url('{{ resource_path('fonts/DroidSansFallbackFull.ttf') }}') format('truetype');
        }
        @page {
            size: A4 portrait;
            margin: 18mm 20mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'DejaVu Sans', 'Droid Sans Fallback', sans-serif;
            font-size: 10px;
            color: #111827;
            line-height: 1.65;
            margin: 0;
            padding: 0;
        }
        .title-zh {
            font-family: 'Droid Sans Fallback', 'DejaVu Sans', sans-serif;
            font-size: 17px;
            font-weight: bold;
            text-align: center;
            color: #0f172a;
            margin: 0 0 6px 0;
        }
        .title-pt {
            font-size: 12px;
            font-weight: bold;
            text-align: center;
            color: #0f172a;
            margin: 0 0 8px 0;
        }
        .subtitle-company {
            font-family: 'Droid Sans Fallback', 'DejaVu Sans', sans-serif;
            font-size: 9.5px;
            text-align: center;
            color: #1f2937;
            margin: 0 0 18px 0;
        }
        .chapter-zh {
            font-family: 'Droid Sans Fallback', 'DejaVu Sans', sans-serif;
            font-size: 12.5px;
            font-weight: bold;
            color: #0f172a;
            margin: 16px 0 3px 0;
            page-break-after: avoid;
        }
        .chapter-pt {
            font-size: 10.5px;
            font-weight: bold;
            color: #0f172a;
            margin: 0 0 7px 0;
            page-break-after: avoid;
        }
        .article-zh {
            font-family: 'Droid Sans Fallback', 'DejaVu Sans', sans-serif;
            text-align: left;
            margin: 0 0 4px 0;
            font-size: 10px;
            color: #111827;
        }
        .article-pt {
            text-align: justify;
            margin: 0 0 9px 0;
            font-size: 9.5px;
            color: #1f2937;
        }
        .appendix-title {
            font-family: 'Droid Sans Fallback', 'DejaVu Sans', sans-serif;
            text-align: center;
            font-size: 10px;
            font-weight: bold;
            color: #0f172a;
            margin: 22px 0 8px 0;
            page-break-after: avoid;
        }
        .info-table {
            font-family: 'Droid Sans Fallback', 'DejaVu Sans', sans-serif;
            width: 100%;
            border-collapse: collapse;
            margin: 0 0 24px 0;
            page-break-inside: avoid;
        }
        .info-table th,
        .info-table td {
            border: 1px solid #1f2937;
            padding: 5px 8px;
            font-size: 9.5px;
            text-align: left;
            vertical-align: middle;
        }
        .info-table th {
            background-color: #d9d9d9;
            font-weight: bold;
            color: #0f172a;
        }
        .footer-sign {
            font-family: 'Droid Sans Fallback', 'DejaVu Sans', sans-serif;
            text-align: right;
            font-size: 10px;
            line-height: 1.8;
            color: #0f172a;
            margin-top: 18px;
            page-break-inside: avoid;
        }
    </style>
</head>
<body>
@php
    $companyDisplay = $companyName ?: ($tenant?->name ?: 'Empresa');
    $fuelStd = !empty($fuelStandard) ? $fuelStandard : '8';
    $compRate = !empty($compensationRate) ? $compensationRate : '30%';
    $pubDateObj = !empty($publicationDate) ? \Carbon\Carbon::parse($publicationDate) : now();
    $ptMonths = [
        1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril',
        5 => 'maio', 6 => 'junho', 7 => 'julho', 8 => 'agosto',
        9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro',
    ];
    $pubYear = $pubDateObj->format('Y');
    $pubMonth = $pubDateObj->format('m');
    $pubDay = $pubDateObj->format('d');
    $pubMonthPt = $ptMonths[(int) $pubDateObj->format('n')] ?? $pubDateObj->format('m');
    $cell = static fn ($val) => (is_string($val) && trim($val) !== '') ? trim($val) : '××';
@endphp

@include('pdf.partials.company-header', [
    'accentColor' => '#0f172a',
    'compact' => true,
])

<div class="title-zh">外勤公务专用小轿车管理规章制度</div>
<div class="title-pt">Regulamento de Gestão do Veículo Ligeiro ao Serviço Externo</div>
<div class="subtitle-company">
    {{ $companyDisplay }}（中葡双语 / Bilingue Chinês-Português）
</div>

<div class="chapter-zh">第一章 总则</div>
<div class="chapter-pt">Capítulo I — Disposições Gerais</div>

<p class="article-zh">第一条 为规范公司外勤专用小轿车的配备、使用与日常管理，保障外勤公务安全、高效开展，明确公司与驾驶人员的权利义务，特制定本制度。</p>
<p class="article-pt">Artigo 1.º O presente regulamento é elaborado para normalizar a atribuição, a utilização e a gestão diária do veículo ligeiro destinado ao serviço externo, garantir a realização segura e eficiente das tarefas externas e definir os direitos e deveres da empresa e do condutor.</p>

<p class="article-zh">第二条 本制度适用于公司配备、专门用于外勤公务活动的小轿车，以及经公司批准驾驶该车的在职员工。</p>
<p class="article-pt">Artigo 2.º Este regulamento aplica-se ao veículo ligeiro atribuído pela empresa e exclusivamente afetado ao serviço externo, bem como aos trabalhadores que, por autorização da empresa, o conduzem.</p>

<p class="article-zh">第三条 公司车辆仅限用于公务外勤活动，包括拜访客户、办理业务、办理银行或政府机构手续、运送物资等与公务相关的事项；不得用于任何私人用途。</p>
<p class="article-pt">Artigo 3.º O veículo da empresa destina-se exclusivamente a tarefas de serviço externo, nomeadamente visitas a clientes, diligências de trabalho, operações junto de bancos ou organismos públicos e transporte de materiais relacionados com o serviço; não pode ser usado para qualquer fim privado.</p>

<div class="chapter-zh">第二章 车辆配备与使用范围</div>
<div class="chapter-pt">Capítulo II — Atribuição e Âmbito de Uso</div>

<p class="article-zh">第四条 车辆根据外勤工作需要配备，由公司统一登记造册，明确车牌号、车型、归属部门及指定驾驶人员。</p>
<p class="article-pt">Artigo 4.º O veículo é atribuído em função das necessidades do serviço externo e registado pela empresa, com indicação da matrícula, do modelo, do departamento responsável e do condutor designado.</p>

<p class="article-zh">第五条 车辆不得私用、不得转借他人驾驶，不得用于经营性活动或与公务无关的事项；非公务时间车辆应停放在公司指定地点，并锁好门窗。</p>
<p class="article-pt">Artigo 5.º O veículo não pode ser usado para fins privados, nem emprestado a terceiros para condução, nem utilizado em atividades comerciais ou em assuntos alheios ao serviço; fora do horário de serviço, deve ser estacionado no local designado pela empresa, com portas e janelas trancadas.</p>

<div class="chapter-zh">第三章 驾驶人员资质</div>
<div class="chapter-pt">Capítulo III — Qualificações do Condutor</div>

<p class="article-zh">第六条 驾驶人员须持有合法有效、与准驾车型相符的机动车驾驶证，驾驶证复印件报公司备案；严禁无证、准驾不符或证件已过期的人员驾车。</p>
<p class="article-pt">Artigo 6.º O condutor deve ser titular de carta de condução válida e habilitada para a categoria correspondente, cuja cópia é arquivada na empresa; é proibida a condução por pessoa sem licença, com categoria incompatível ou com documento caducado.</p>

<p class="article-zh">第七条 驾驶人员应熟悉车辆性能、保险及救援安排，自觉遵守当地道路交通法规，安全文明驾驶。</p>
<p class="article-pt">Artigo 7.º O condutor deve conhecer as características do veículo, o seguro e os meios de socorro, cumprir as regras de trânsito locais e conduzir de forma segura e civilizada.</p>

<div class="chapter-zh">第四章 用车申请与调度</div>
<div class="chapter-pt">Capítulo IV — Pedido e Distribuição</div>

<p class="article-zh">第八条 使用车辆长途或跨区域用车，须报上级负责人批准。</p>
<p class="article-pt">Artigo 8.º A utilização de um veículo para viagens de longa distância ou entre regiões requer a aprovação de um superior.</p>

<p class="article-zh">第九条 出车前与返回后，驾驶人员应如实登记行车里程、时间、事由及随车人员，形成用车记录，作为车辆使用与费用核算的依据。</p>
<p class="article-pt">Artigo 9.º Antes da saída e após o regresso, o condutor deve registar fielmente a quilometragem, o horário, o motivo da deslocação e os acompanhantes, constituindo o registo de utilização base para o controlo do uso e dos custos do veículo.</p>

<div class="chapter-zh">第五章 车辆日常管理</div>
<div class="chapter-pt">Capítulo V — Gestão Diária do Veículo</div>

<p class="article-zh">第十条 车辆应按规定周期进行保养和年检，保持证照齐全有效；发现故障应及时报修，严禁车辆带故障上路。</p>
<p class="article-pt">Artigo 10.º O veículo deve ser submetido a manutenção periódica e à inspeção obrigatória nos prazos previstos, mantendo a documentação completa e válida; avarias detetadas devem ser reparadas atempadamente, sendo proibido circular com veículo avariado.</p>

<p class="article-zh">第十一条 公司按规定为车辆投保相应保险；驾驶人员应配合办理保险、报案及理赔等相关手续。</p>
<p class="article-pt">Artigo 11.º A empresa subscreve os seguros obrigatórios e contratados para o veículo; o condutor deve colaborar nos procedimentos de seguro, participação de sinistro e reclamação.</p>

<p class="article-zh">第十二条 驾驶人员应保持车内外整洁，定期检查轮胎、灯光、油料及随车工具；非公务时间按规定停放。</p>
<p class="article-pt">Artigo 12.º O condutor deve manter o veículo limpo por dentro e por fora e verificar regularmente pneus, iluminação, combustível e ferramentas a bordo; fora do serviço, deve estacionar conforme as regras.</p>

<div class="chapter-zh">第六章 费用管理</div>
<div class="chapter-pt">Capítulo VI — Gestão de Custos</div>

<p class="article-zh">第十三条 燃油费用按公司核定的油耗标准管理，凭有效票据据实报销；超出标准部分由责任人承担（标准：{{ $fuelStd }}升/百公里）。</p>
<p class="article-pt">Artigo 13.º Os encargos de combustível são geridos de acordo com o consumo padrão fixado pela empresa e reembolsados mediante documentos válidos; o valor excedente ao padrão é suportado pelo responsável (padrão: {{ $fuelStd }} L/100 km).</p>

<p class="article-zh">第十四条 车辆维修须事先申报，经公司批准后到指定或认可地点进行；未经批准擅自发生的维修费用，公司不予报销。</p>
<p class="article-pt">Artigo 14.º As reparações devem ser previamente comunicadas e, após aprovação da empresa, efetuadas em oficina designada ou autorizada; as despesas de reparação efetuadas sem aprovação não serão reembolsadas.</p>

<p class="article-zh">第十五条 因驾驶人员交通违章产生的罚款及记分由责任人承担；事故相关费用按本制度第八章的规定处理。</p>
<p class="article-pt">Artigo 15.º As multas e pontos resultantes de infrações de trânsito imputáveis ao condutor são por ele suportados; os encargos relativos a acidentes são tratados nos termos do Capítulo VIII deste regulamento.</p>

<div class="chapter-zh">第七章 安全驾驶与行为规范</div>
<div class="chapter-pt">Capítulo VII — Segurança e Conduta</div>

<p class="article-zh">第十六条 驾驶人员应安全驾驶、系好安全带，按限速行驶；严禁酒后驾驶、疲劳驾驶、超速、闯红灯及其他交通违法行为。</p>
<p class="article-pt">Artigo 16.º O condutor deve conduzir com segurança, usar cinto de segurança e respeitar os limites de velocidade; é proibida a condução sob efeito de álcool, em estado de fadiga, com excesso de velocidade, em infracção ao sinal vermelho ou outras infrações.</p>

<p class="article-zh">第十七条 严禁私用公车、转借车辆、搭乘无关人员、装载违禁或危险物品，不得擅自改变车辆用途。</p>
<p class="article-pt">Artigo 17.º É proibido usar o veículo em serviço para fins privados, emprestá-lo, transportar pessoas não autorizadas ou produtos ilícitos ou perigosos, bem como alterar arbitrariamente a sua finalidade.</p>

<p class="article-zh">第十八条 车辆由指定驾驶人员使用；确需更换驾驶人的，须经公司同意并办理车辆交接记录，核对车况与证件。</p>
<p class="article-pt">Artigo 18.º O veículo é utilizado pelo condutor designado; caso seja necessário substituir o condutor, deve haver autorização da empresa e registo de entrega do veículo, com conferência do estado e dos documentos.</p>

<div class="chapter-zh">第八章 事故与违章处理</div>
<div class="chapter-pt">Capítulo VIII — Acidentes e Infrações</div>

<p class="article-zh">第十九条 发生交通事故时，应先确保人员安全，及时报警并通知公司，保护现场，配合交警调查及保险理赔；不得逃逸，不得隐瞒事故。</p>
<p class="article-pt">Artigo 19.º Em caso de acidente, deve garantir-se primeiramente a segurança das pessoas, acionar-se atempadamente a autoridade competente e informar a empresa, preservando o local e colaborando-se na investigação e no seguro; é proibido fugir ao local ou ocultar o sinistro.</p>

<p class="article-zh">第二十条 事故责任依交警认定及保险条款划分；因驾驶人员过错造成公司或第三方损失的，按公司规定及法律规定承担相应责任（赔偿比例：{{ $compRate }}）。</p>
<p class="article-pt">Artigo 20.º A responsabilidade pelo acidente é definida de acordo com a decisão da autoridade de trânsito e as cláusulas do seguro; havendo culpa do condutor em prejuízos causados à empresa ou a terceiros, este assume a respetiva responsabilidade nos termos das regras internas e da lei (percentagem de indemnização: {{ $compRate }}).</p>

<p class="article-zh">第二十一条 违章罚款及记分由驾驶人员承担；多次违章或发生重大过失的，公司可取消其用车资格。</p>
<p class="article-pt">Artigo 21.º As multas e pontos de infração são suportados pelo condutor; em caso de infrações reiteradas ou de falta grave, a empresa pode retirar-lhe o direito de utilizar o veículo.</p>

<div class="chapter-zh">第九章 违规责任追究</div>
<div class="chapter-pt">Capítulo IX — Responsabilidades por Infrações</div>

<p class="article-zh">第二十二条 对私用公车、转借他人、无证驾驶、酒后驾驶、隐瞒事故、虚报费用等行为，视情节轻重给予批评教育、扣减相关补贴、赔偿损失，直至纪律处分。</p>
<p class="article-pt">Artigo 22.º Por condutas como uso privado do veículo, empréstimo a terceiros, condução sem licença, condução sob efeito de álcool, ocultação de acidente ou declaração fraudulenta de despesas, a empresa pode aplicar, conforme a gravidade, censura, redução de subsídios, indemnização por prejuízos ou, até, sanção disciplinar.</p>

<p class="article-zh">第二十三条 因违规驾驶或保管不善造成车辆损坏、丢失或第三方损失的，责任人应按责任比例予以赔偿。</p>
<p class="article-pt">Artigo 23.º Havendo danos ou perda do veículo ou prejuízos a terceiros causados por condução irregular ou má conservação, o responsável indemniza na proporção da sua responsabilidade.</p>

<div class="chapter-zh">第十章 附则</div>
<div class="chapter-pt">Capítulo X — Disposições Finais</div>

<p class="article-zh">第二十四条 本制度未尽事宜，按公司其他规章制度及当地法律法规执行；本制度由公司负责解释与处理。</p>
<p class="article-pt">Artigo 24.º Os casos omissos neste regulamento são regidos pelas demais normas internas da empresa e pela legislação local; a interpretação e a aplicação deste regulamento são da competência da empresa.</p>

<p class="article-zh">第二十五条 本制度自发布之日起施行，公司可根据实际情况予以修订。</p>
<p class="article-pt">Artigo 25.º O presente regulamento entra em vigor na data da sua publicação e pode ser revisto pela empresa em função das circunstâncias.</p>

<div class="appendix-title">附表 &nbsp; 车辆基本信息登记表 &nbsp; Ficha de Identificação do Veículo</div>
<table class="info-table">
    <tr>
        <th style="width: 42%;">项目 Item</th>
        <th style="width: 58%;">内容 Conteúdo</th>
    </tr>
    <tr>
        <td>车牌号 Matrícula</td>
        <td>{{ $cell($licensePlate ?? '') }}</td>
    </tr>
    <tr>
        <td>车型 Modelo</td>
        <td>{{ $cell($vehicleModel ?? '') }}</td>
    </tr>
    <tr>
        <td>归属部门 Departamento</td>
        <td>{{ $cell($departmentName ?? '') }}</td>
    </tr>
    <tr>
        <td>指定驾驶人员 Condutor designado</td>
        <td>{{ $cell($driverName ?? '') }}</td>
    </tr>
    <tr>
        <td>驾驶证编号 Carta de condução n.º</td>
        <td>{{ $cell($driverLicense ?? '') }}</td>
    </tr>
    <tr>
        <td>保险到期日 Validade do seguro</td>
        <td>{{ $cell($insuranceExpiry ?? '') }}</td>
    </tr>
</table>

<div class="footer-sign">
    <div>{{ $companyDisplay }}</div>
    <div>发布日期：{{ $pubYear }} 年 {{ $pubMonth }} 月 {{ $pubDay }} 日 &nbsp;&nbsp; Data de publicação: {{ $pubDay }} de {{ $pubMonthPt }} de {{ $pubYear }}</div>
</div>
</body>
</html>
