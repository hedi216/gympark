@extends('emails.layout')
@section('title', $subject)
@section('preheader', $preheader)
@section('eyebrow', $eyebrow)
@section('heading', $heading)
@section('intro'){!! nl2br(e($intro)) !!}@endsection
@section('content')
@foreach ($cards as $card)
        <tr>
          <td style="padding:20px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $tone['card'] }}" style="background-color:{{ $tone['card'] }};border:1px solid {{ $tone['border'] }};border-radius:14px;">
              <tr>
                <td style="padding:20px 22px;">
                  <p style="margin:0 0 14px;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:{{ $tone['accent'] }};font-weight:bold;">{{ $card['label'] }}</p>
@foreach ($card['rows'] as [$name, $value])
                  <p style="margin:0 0 4px;font-size:13px;color:#a9b3ac;">{{ $name }}</p>
                  <p style="margin:0 0 {{ $loop->last ? '0' : '14px' }};font-size:{{ $loop->first ? '17px' : '15px' }};font-weight:bold;color:#ffffff;word-break:break-word;">{{ $value }}</p>
@endforeach
                </td>
              </tr>
            </table>
          </td>
        </tr>
@endforeach
@foreach ($paragraphs as $paragraph)
        <tr>
          <td style="padding:{{ $loop->first ? '22px' : '10px' }} 32px 0;font-size:14px;line-height:1.6;color:#c3cbc5;">
            <p style="margin:0;">{{ $paragraph }}</p>
          </td>
        </tr>
@endforeach
        <tr>
          <td style="padding:22px 32px 28px;font-size:14px;line-height:1.6;color:#c3cbc5;">
            <p style="margin:0;">Cordialement,<br><strong style="color:#f4f6f1;">Comeleon Studio</strong></p>
          </td>
        </tr>
@endsection
