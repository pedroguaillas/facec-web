{{--
    Pie de marca en los RIDE/PDF.
    $fixed = true: dompdf lo repite al pie de cada página (dentro del margen inferior de @page).
    $fixed = false: línea normal al final del documento (ticket de impresión continua).
    $bottom: posición respecto del borde inferior del contenido; negativa = dentro
    del margen inferior de la hoja. El layout debe dejar margen suficiente (en dompdf
    el margen efectivo es el de <html>), o el pie queda fuera de la hoja o sobre el contenido.
--}}
@php($fixed ??= true)
@php($bottom ??= '-20px')
<div style="{{ $fixed ? "position: fixed; bottom: {$bottom}; left: 0; right: 0;" : 'margin-top: 1em;' }} text-align: center; font-size: 8px; font-family: sans-serif; color: #888;">
    Documento generado por FACEC · www.facec.ec
</div>
