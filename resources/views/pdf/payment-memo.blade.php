<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Memorando de Pagamento — TFD/MT</title>
    <style>
        @page {
            size: A4 portrait;
        }

        body, p, div, table, td, th {
            margin: 0;
            padding: 0;
        }

        /*
         * No Dompdf a margem do <html> é a margem da página.
         * Margem visível de 12mm em todos os lados: embaixo reserva 12mm + o rodapé fixo (18mm) + 4mm de respiro.
         */
        html {
            margin: 12mm 12mm 34mm 12mm;
        }

        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 10.5pt;
            line-height: 1.35;
            color: #000000;
        }

        /* ---------- Cabeçalho ---------- */
        .header-table {
            width: 100%;
            border-collapse: collapse;
        }

        .header-table td {
            vertical-align: top;
        }

        .header-side {
            width: 25%;
        }

        .header-logo {
            width: 50%;
            text-align: center;
        }

        /* Logo da SES em 75% da coluna, com o fio superior na mesma largura. */
        .header-logo-frame {
            width: 75%;
            margin: 0 auto;
            border-top: 1px solid #555555;
            padding-top: 4px;
        }

        .header-logo img {
            width: 100%;
        }

        .stamp-box {
            float: right;
            width: 26mm;
            border: 1px solid #000000;
            padding: 3px 5px;
            font-family: 'Times New Roman', Times, serif;
            font-size: 8pt;
            line-height: 1.7;
        }

        .stamp-center {
            text-align: center;
        }

        .header-subtitle {
            text-align: center;
            font-size: 10.5pt;
            line-height: 1.3;
            margin-top: 2px;
            padding-bottom: 6px;
            border-bottom: 2px solid #000000;
        }

        .header-subtitle .tfd {
            font-family: 'Times New Roman', Times, serif;
            font-size: 9pt;
        }

        .doc-number {
            text-align: center;
            font-weight: bold;
            font-size: 10.5pt;
            margin-top: 12px;
        }

        .issue-date {
            text-align: right;
            margin-top: 20px;
            margin-bottom: 10px;
        }

        /* ---------- Texto ---------- */
        .greeting {
            margin-left: 40px;
        }

        .paragraph {
            text-align: justify;
            text-indent: 40px;
        }

        .paragraph-loose {
            line-height: 1.6;
        }

        .spaced {
            margin-top: 4px;
        }

        /* ---------- Tabela de diárias ---------- */
        .memo-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
            font-size: 8pt;
        }

        .memo-table th,
        .memo-table td {
            border: 1px solid #000000;
            text-align: center;
            vertical-align: middle;
            padding: 4px 6px;
        }

        .memo-table th {
            font-weight: bold;
            line-height: 1.1;
        }

        .memo-table .stack div {
            padding: 4px 0;
        }

        .memo-table .body-cell {
            padding-top: 10px;
            padding-bottom: 10px;
        }

        .memo-table .empty {
            border-right: 1px solid #000000;
        }

        .legend {
            margin-left: 40px;
            margin-top: 2px;
            font-size: 9pt;
        }

        .obs {
            margin-left: 40px;
            margin-top: 2px;
            margin-bottom: 6px;
            font-size: 9pt;
        }

        /* ---------- Dotação ---------- */
        .budget {
            margin-left: 40px;
            margin-top: 4px;
            line-height: 1.7;
        }

        /* ---------- Rodapé fixo ---------- */
        .footer {
            position: fixed;
            left: 0;
            right: 0;
            bottom: -22mm;
            height: 18mm;
            border-top: 2px solid #000000;
            padding-top: 3px;
        }

        .footer-table {
            width: 100%;
            border-collapse: collapse;
        }

        .footer-table td {
            vertical-align: top;
        }

        .footer-logo {
            width: 26%;
        }

        .footer-logo img {
            width: 42mm;
        }

        .footer-address {
            text-align: center;
            font-family: 'Times New Roman', Times, serif;
            font-size: 9.5pt;
            line-height: 1.35;
        }

        .footer-spacer {
            width: 14%;
        }
    </style>
</head>
<body>

    {{-- RODAPÉ (repetido em todas as páginas) --}}
    <div class="footer">
        <table class="footer-table">
            <tr>
                <td class="footer-logo">
                    @if ($memo['logo_sus'])
                        <img src="{{ $memo['logo_sus'] }}" alt="SUS">
                    @endif
                </td>
                <td class="footer-address">
                    Palácio Paiaguás, Rua D, s/n, Bloco 5, Centro Político Administrativo<br>
                    CEP: 78049-902 • Cuiabá • Mato Grosso • mt.gov.br
                </td>
                <td class="footer-spacer"></td>
            </tr>
        </table>
    </div>

    {{-- CABEÇALHO --}}
    <table class="header-table">
        <tr>
            <td class="header-side"></td>
            <td class="header-logo">
                <div class="header-logo-frame">
                    @if ($memo['logo_ses'])
                        <img src="{{ $memo['logo_ses'] }}" alt="SES - Governo de Mato Grosso">
                    @endif
                </div>
            </td>
            <td class="header-side">
                <div class="stamp-box">
                    Rub.__________<br>
                    Folha nº_______<br>
                    <div class="stamp-center">TFD/COORD.</div>
                </div>
            </td>
        </tr>
    </table>

    <div class="header-subtitle">
        Secretaria Adjunta do Complexo Regulador<br>
        Superintendência de Regulação / Coordenadoria de Tratamento Fora de Domicilio <span class="tfd">– TFD</span>
    </div>

    <div class="doc-number">DOCUMENTO Nº. {{ $memo['document_label'] }}</div>

    <div class="issue-date">{{ $memo['issue_date'] }}</div>

    {{-- TEXTO INICIAL --}}
    <p class="greeting">Prezado(a) Senhor(a):</p>
    <p class="paragraph">
        Vimos solicitar, por meio deste pagamento de ajuda de custo para o <strong>{{ $memo['sigadoc'] }}</strong>
        e código do credor <strong>{{ $memo['creditor'] }}</strong> refere o(a) paciente
        <strong>{{ $memo['patient_name'] }}</strong> com diagnóstico de <strong>CID {{ $memo['cid_code'] }}</strong>
        e tem como acompanhante <strong>{{ $memo['escort_names'] }}</strong> realiza tratamento na
        <strong>{{ $memo['hospital_name'] }}</strong> na cidade de <strong>{{ $memo['hospital_location'] }}</strong>.
        Autorização dada pelo (a) médico (a) regulador (a) <strong>Dr. {{ $memo['doctor_name'] }}</strong>
        conforme especificação abaixo:
    </p>

    {{-- TABELA DE DIÁRIAS --}}
    <table class="memo-table">
        <colgroup>
            <col style="width: 22%">
            <col style="width: 21%">
            <col style="width: 20%">
            <col style="width: 20%">
            <col style="width: 17%">
        </colgroup>
        <thead>
            <tr>
                <th>DATA DA CONSULTA</th>
                <th>QUANTIDADE DE DIÁRIAS</th>
                <th>VALOR DE DIÁRIAS</th>
                <th>VALOR TOTAL DE DIÁRIAS</th>
                <th>VALOR TOTAL A PAGAR</th>
            </tr>
        </thead>
        <tbody>
            @if (count($memo['rows']) > 0)
                <tr>
                    <td class="body-cell">{{ $memo['consultation_period'] }}</td>
                    <td class="body-cell stack">
                        @foreach ($memo['rows'] as $row)
                            <div>{{ $row['label'] }}</div>
                        @endforeach
                    </td>
                    <td class="body-cell stack">
                        @foreach ($memo['rows'] as $row)
                            <div>{{ $row['line'] }}</div>
                        @endforeach
                    </td>
                    <td class="body-cell">{{ $memo['total_days'] }} D = {{ $memo['total_value'] }}</td>
                    <td class="body-cell">{{ $memo['total_value'] }}</td>
                </tr>
            @else
                <tr>
                    <td colspan="5" class="body-cell">Nenhuma diária registrada.</td>
                </tr>
            @endif
            <tr>
                <td colspan="3" class="empty"></td>
                <td>{{ $memo['total_days'] }} D = {{ $memo['total_value'] }}</td>
                <td>{{ $memo['total_value'] }}</td>
            </tr>
        </tbody>
    </table>

    <p class="legend">*PAC = Paciente &nbsp;&nbsp;*AC = Acompanhante &nbsp;&nbsp;*DOA = Doador</p>
    <p class="obs"><strong>OBS:</strong> VALOR REQUERIDO CONSIDERANDO PERÍODO DE INTERNAÇÃO DE PACIENTE</p>

    {{-- FUNDAMENTAÇÃO LEGAL --}}
    <p class="paragraph paragraph-loose spaced">
        Solicitação se embasa na <strong>Portaria SAS/MS n° 055 de 24.02.1999</strong>, Resolução CIB/MT n° 294 de
        06/07/2023 e n° 776, de 14/12/2023 com os valores das diárias calculadas através da Portaria SAS/MS
        nº. 2488, de 02/10/2007; <strong>para as viagens realizadas a partir de 10/03/2022, da Portaria
        241/2022/GBSES de 11/04/2022 e para as viagens a partir de 14/08/2023 a Portaria 589/2023/GBSES,</strong>
        que dispõe sobre o Financiamento Estadual no valor específico da tabela SIGTAP para o procedimento
        de ajuda de custo ao paciente em Tratamento Fora de Domicilio do Sistema Único de Saúde – SUS dos
        pacientes do Estado de MT.
    </p>

    <p class="paragraph spaced">
        A quantidade de diárias solicitadas obedece ao Manual de Normatização de Tratamento Fora de
        Domicilio/TFD do Estado de Mato Grosso, aprovado pela Resolução CIB/MT nº 776, de 14/12/2023,
        conforme item 9.0-DA AJUDA DE CUSTO, subitens 9.1 e 9.2.
    </p>

    <p class="paragraph">
        Informamos que a classificação no Plano de Trabalho Anual/PTA {{ $memo['pta_year'] }} é a seguinte:
    </p>

    {{-- DOTAÇÃO ORÇAMENTÁRIA --}}
    <div class="budget">
        DOTAÇÃO ORÇAMENTÁRIA:<br>
        <strong>Programa</strong>: {{ $memo['budget']['program'] }}<br>
        <strong>Projeto Atividade</strong>: {{ $memo['budget']['active_project'] }}<br>
        <strong>Natureza da Despesa</strong>: {{ $memo['budget']['nature_of_expenditure'] }}<br>
        <strong>Fonte</strong>: {{ $memo['budget']['source'] }}<br>
        <strong>Valor Total</strong>: {{ $memo['total_value'] }}
    </div>

</body>
</html>