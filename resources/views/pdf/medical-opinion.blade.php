<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Parecer Médico — TFD/MT</title>
    <style>
        @page {
            size: A4 portrait;
        }

        /* No Dompdf a margem do <html> é a margem da página. */
        html {
            margin: 12mm 20mm;
        }

        body, p, div, table, td {
            margin: 0;
            padding: 0;
        }

        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 10pt;
            line-height: 1.5;
            color: #111827;
        }

        /* ---------- Cabeçalho ---------- */
        .header {
            text-align: center;
            padding-bottom: 10px;
            border-bottom: 1px solid #d1d5db;
        }

        /* Tabela centralizada: o Dompdf nem sempre centraliza <img> só com text-align. */
        .header-logo {
            margin: 0 auto;
            border-collapse: collapse;
        }

        .header-logo td {
            text-align: center;
            padding: 0;
        }

        .header-logo img {
            display: block;
            width: 62mm;
            margin: 0 auto;
        }

        .header-caption {
            margin-top: 4px;
            font-size: 8pt;
            letter-spacing: 1px;
            color: #374151;
            text-transform: uppercase;
        }

        .title {
            margin-top: 22px;
            font-size: 13pt;
            font-weight: bold;
            letter-spacing: 3px;
            text-align: center;
            color: #111827;
        }

        /* ---------- Identificação ---------- */
        .info {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
        }

        .info td {
            padding: 5px 0;
            vertical-align: top;
            border-bottom: 1px solid #f3f4f6;
        }

        .info .label {
            width: 30%;
            font-size: 8pt;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #374151;
        }

        .info .value {
            font-weight: bold;
            color: #111827;
        }

        /* ---------- Parecer ---------- */
        .opinion {
            margin-top: 22px;
            text-align: justify;
        }

        .opinion p {
            margin-bottom: 8px;
        }

        .opinion ul,
        .opinion ol {
            margin: 0 0 8px 20px;
        }

        /* ---------- Assinatura ---------- */
        .closing {
            margin-top: 30px;
            text-align: right;
        }

        .signature {
            margin: 70px auto 0 auto;
            width: 75mm;
            text-align: center;
            page-break-inside: avoid;
        }

        .signature-line {
            border-top: 1px solid #111827;
            margin-bottom: 5px;
        }

        .signature-name {
            font-weight: bold;
            font-size: 9.5pt;
            color: #111827;
        }

        .signature-role {
            font-size: 8.5pt;
            color: #374151;
        }
    </style>
</head>
<body>

    <div class="header">
        @if ($doc['logo_ses'])
            <table class="header-logo">
                <tr>
                    <td><img src="{{ $doc['logo_ses'] }}" alt="SES - Governo de Mato Grosso"></td>
                </tr>
            </table>
        @endif
        <div class="header-caption">Coordenadoria de Tratamento Fora de Domicílio — TFD</div>
    </div>

    <div class="title">PARECER MÉDICO</div>

    <table class="info">
        <tr>
            <td class="label">Paciente</td>
            <td class="value">{{ $doc['patient_name'] }}</td>
        </tr>
        <tr>
            <td class="label">Diagnóstico (CID-10)</td>
            <td class="value">{{ $doc['diagnosis'] }}</td>
        </tr>
        <tr>
            <td class="label">Unidade de tratamento</td>
            <td class="value">{{ $doc['hospital_name'] }} — {{ $doc['hospital_location'] }}</td>
        </tr>
        <tr>
            <td class="label">Data da consulta</td>
            <td class="value">{{ $doc['consultation_date'] }}</td>
        </tr>
        <tr>
            <td class="label">SIGADOC</td>
            <td class="value">{{ $doc['sigadoc'] }}</td>
        </tr>
    </table>

    {{-- Conteúdo do parecer (HTML do editor) --}}
    <div class="opinion">
        {!! $doc['opinion_html'] !!}
    </div>

    <p class="closing">{{ $doc['issue_date'] }}</p>

    <div class="signature">
        <div class="signature-line"></div>
        <div class="signature-name">Dr(a). {{ $doc['doctor_name'] }}</div>
        <div class="signature-role">Médico(a) Regulador(a)</div>
    </div>

</body>
</html>