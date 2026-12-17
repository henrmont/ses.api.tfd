<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Solicitação de Ajuda de Custo — TFD/MT</title>
    <style>
        @page {
            size: A4 portrait;
        }

        /* No Dompdf a margem do <html> é a margem da página. */
        html {
            margin: 12mm;
        }

        body, p, div, table, td {
            margin: 0;
            padding: 0;
        }

        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 8.5pt;
            line-height: 1.35;
            color: #222222;
        }

        strong {
            color: #000000;
        }

        /* ---------- Cabeçalho ---------- */
        .header-table {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 1px solid #dddddd;
        }

        .header-table td {
            vertical-align: middle;
            padding-bottom: 6px;
        }

        .header-logo {
            width: 30%;
        }

        .header-logo img {
            width: 48mm;
        }

        .header-title {
            width: 50%;
            text-align: center;
            font-size: 10.5pt;
            font-weight: bold;
            line-height: 1.2;
            color: #000000;
        }

        .header-side {
            width: 20%;
        }

        .doc-title {
            text-align: center;
            font-size: 12pt;
            margin: 8px 0 4px 0;
            color: #000000;
        }

        /* ---------- Blocos ---------- */
        .block {
            padding: 4px 2px 5px 2px;
            border-bottom: 2px solid #444444;
        }

        .block p {
            margin-bottom: 5px;
        }

        .block p:last-child {
            margin-bottom: 0;
        }

        .block-last {
            border-bottom: none;
        }

        .label-bold {
            font-weight: bold;
            color: #000000;
        }

        .spacer {
            display: inline-block;
            width: 22px;
        }

        .justify {
            text-align: justify;
        }

        .section-title {
            text-align: center;
            font-size: 12pt;
            margin-top: 6px;
            color: #000000;
        }

        .payment-options {
            text-align: center;
            font-weight: bold;
            font-size: 8pt;
            margin: 2px 0 4px 0;
            padding-bottom: 5px;
            border-bottom: 2px solid #444444;
        }

        .obs {
            font-weight: bold;
            text-align: justify;
            margin-top: 10px;
        }

        .generated-at {
            text-align: right;
            margin-top: 12px;
        }

        .signature {
            margin-top: 28px;
            font-size: 10pt;
            font-weight: bold;
            color: #333333;
        }
    </style>
</head>
<body>

    {{-- CABEÇALHO --}}
    <table class="header-table">
        <tr>
            <td class="header-logo">
                @if ($doc['logo_ses'])
                    <img src="{{ $doc['logo_ses'] }}" alt="SES - Governo de Mato Grosso">
                @endif
            </td>
            <td class="header-title">
                GOVERNO DO ESTADO DE MATO GROSSO<br>
                SECRETARIA DE ESTADO DE SAÚDE<br>
                TFD - TRATAMENTO FORA DOMICÍLIO
            </td>
            <td class="header-side"></td>
        </tr>
    </table>

    <div class="doc-title">SOLICITAÇÃO DE AJUDA DE CUSTO</div>

    {{-- PACIENTE --}}
    <div class="block">
        <p><span class="label-bold">Paciente:</span> {{ $doc['patient_name'] }}</p>
    </div>

    <div class="block">
        <p>Eu, <strong>{{ $doc['patient_name'] }}</strong></p>
        <p>Portador do <strong>{{ $doc['patient_document'] }}</strong></p>
        <p>Residente e domiciliado na <strong>{{ $doc['patient_address'] }}</strong></p>
        <p>
            Telefone: <strong>{{ $doc['patient_phone'] }}</strong>
            <span class="spacer"></span>
            Celular: <strong>{{ $doc['patient_cellphone'] }}</strong>
        </p>
    </div>

    <div class="block">
        <p><span class="label-bold">Acompanhante(s):</span> {{ $doc['escort_names'] }}</p>
    </div>

    <div class="block">
        <p>Usuário do SUS/TFD/MT, especialidade: <strong>{{ $doc['specialty'] }}</strong></p>
        <p>Diagnóstico: <strong>{{ $doc['diagnosis'] }}</strong></p>
    </div>

    <div class="block">
        <p>
            Consulta agendada no: <strong>{{ $doc['hospital_name'] }}</strong>
            <span class="spacer"></span>
            Cidade: <strong>{{ $doc['hospital_location'] }}</strong>
        </p>
        <p>(Desde) Na data de: <strong>{{ $doc['consultation_date'] ?? 'NÃO INFORMADO' }}</strong></p>
    </div>

    <div class="block">
        <p class="justify">
            Conforme o item 9.1 e 9.2 do manual do TFD aprovado pela RESOLUÇÃO CIB/MT Nº 776 DE 14 DE DEZEMBRO DE 2023,
            baseado na portaria SAS nº 055/99, o paciente Pré e Pós-transplante e o acompanhante tem direito a 15 (quinze)
            diárias iniciais, e pacientes de outras patologias tem direito a 5 (cinco) diárias iniciais, e a partir da
            segunda consulta, tem direito a 15 (quinze) diárias. Caso o paciente e acompanhante permanecerem no seu destino
            por período inferior, as diárias não utilizadas serão abatidas no próximo agendamento do paciente.
        </p>
        <p>Dr(a). <strong>{{ $doc['doctor_name'] }}</strong></p>
    </div>

    <div class="block">
        <p>
            Data: <strong>{{ $doc['request_date'] }}</strong>
            <span class="spacer"></span>
            Assinatura: <strong>EM ANEXO</strong>
            <span class="spacer"></span>
            Número SIGADOC: <strong>{{ $doc['sigadoc'] }}</strong>
        </p>
    </div>

    {{-- PAGAMENTO --}}
    <div class="section-title">DADOS PARA EFETUAÇÃO DO PAGAMENTO</div>
    <div class="payment-options">
        ( {{ $doc['bank_transfer'] ? 'X' : ' ' }} ) Pagamento em conta bancária
        <span class="spacer"></span><span class="spacer"></span>
        ( {{ $doc['bank_transfer'] ? ' ' : 'X' }} ) Pagamento por ordem bancária
    </div>

    <div class="block block-last">
        <p>Em nome de <strong>{{ $doc['beneficiary_name'] }}</strong></p>
        <p>Portador do <strong>{{ $doc['beneficiary_doc'] }}</strong></p>
        <p>
            Banco: <strong>{{ $doc['bank'] }}</strong>
            &nbsp;&nbsp;Agência: <strong>{{ $doc['agency'] }}</strong>
            &nbsp;&nbsp;Conta: <strong>{{ $doc['account'] }}</strong>
        </p>
    </div>

    {{-- USO DO TFD --}}
    <div class="section-title">PARA USO EXCLUSIVO DO TFD</div>
    <p>
        Valor: <strong>{{ $doc['total_value'] }}</strong>
        <span class="spacer"></span><span class="spacer"></span>
        <strong>( &nbsp;) Débito &nbsp;&nbsp;( X ) Crédito</strong>
    </p>

    <p class="obs">OBS: {{ $doc['observation'] }}</p>

    <p class="generated-at">Data: <strong>{{ $doc['generated_at'] }}</strong></p>

    <p class="signature">Funcionário do TFD (carimbo e assinatura): ___________________________</p>

</body>
</html>