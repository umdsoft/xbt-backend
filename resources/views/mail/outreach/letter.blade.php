{{--
    Outreach letter — HTML part (docs/outreach/PLAN-send.md §7a).

    Rules for this template:
    - every value is escaped with {{ }}; the only {!! !!} output is $paragraphs,
      which LetterBody has already escaped piece by piece (untrusted AI text);
    - tables + inline styles only; no web fonts, scripts, images or tracking;
      works in Gmail, Outlook (Word engine) and Apple Mail;
    - light design with explicit colours that survive clients' automatic dark mode.
    Changing this file does not require re-approving letters: the approval hash
    covers subject + body only.
--}}
<!DOCTYPE html>
<html lang="{{ $lang }}" xmlns="http://www.w3.org/1999/xhtml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="x-apple-disable-message-reformatting">
<meta name="format-detection" content="telephone=no, date=no, address=no, email=no">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>{{ $subject }}</title>
<!--[if mso]><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml><![endif]-->
</head>
<body style="margin:0;padding:0;width:100%;background-color:#eef1f5;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
<div style="display:none;max-height:0;max-width:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;">{{ $preheader }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#eef1f5" style="width:100%;background-color:#eef1f5;border-collapse:collapse;">
<tr>
<td align="center" style="padding:28px 12px 28px 12px;">
<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" align="center"><tr><td><![endif]-->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid #d7dde5;border-collapse:collapse;">
    {{-- Header band: text wordmark (no logo image to be blocked). --}}
    <tr>
        <td bgcolor="#12304f" style="background-color:#12304f;padding:24px 32px 22px 32px;">
            <div style="font-family:'Segoe UI',Helvetica,Arial,sans-serif;font-size:11px;line-height:16px;letter-spacing:2px;text-transform:uppercase;color:#c8d5e6;">{{ $labels['region'] }}</div>
            <div style="font-family:Georgia,'Times New Roman',Times,serif;font-size:22px;line-height:30px;color:#ffffff;padding-top:4px;">{{ $labels['tagline'] }}</div>
        </td>
    </tr>
    <tr>
        <td bgcolor="#b8913a" height="3" style="background-color:#b8913a;height:3px;line-height:3px;font-size:3px;mso-line-height-rule:exactly;">&nbsp;</td>
    </tr>
    {{-- Letter body (approved text). --}}
    <tr>
        <td style="padding:34px 32px 10px 32px;font-family:'Segoe UI',Helvetica,Arial,sans-serif;font-size:16px;line-height:26px;color:#1f2933;word-wrap:break-word;overflow-wrap:break-word;">
@foreach ($paragraphs as $paragraph)
            <p style="margin:0 0 16px 0;font-family:'Segoe UI',Helvetica,Arial,sans-serif;font-size:16px;line-height:26px;color:#1f2933;">{!! $paragraph !!}</p>
@endforeach
        </td>
    </tr>
    {{-- Signature: the real sender identity (SPEC §4.3). --}}
@if (! empty($identity))
    <tr>
        <td style="padding:6px 32px 32px 32px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
                <tr>
                    <td style="border-top:1px solid #e1e6ec;padding-top:18px;font-family:'Segoe UI',Helvetica,Arial,sans-serif;font-size:14px;line-height:21px;color:#52606d;">
@isset($identity['name'])
                        <div style="font-size:16px;line-height:24px;font-weight:bold;color:#12304f;">{{ $identity['name'] }}</div>
@endisset
@isset($identity['title'])
                        <div>{{ $identity['title'] }}</div>
@endisset
@isset($identity['organization'])
                        <div>{{ $identity['organization'] }}</div>
@endisset
@isset($identity['address'])
                        <div style="color:#6b7785;">{{ $identity['address'] }}</div>
@endisset
                    </td>
                </tr>
            </table>
        </td>
    </tr>
@endif
</table>
{{-- Footer: why the recipient gets this letter + one-click opt-out (same URL as List-Unsubscribe). --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;border-collapse:collapse;">
    <tr>
        <td style="padding:18px 32px 0 32px;font-family:'Segoe UI',Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:#5f6b7a;">
            <p style="margin:0 0 8px 0;font-family:'Segoe UI',Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:#5f6b7a;">{{ $labels['why'] }}</p>
            <p style="margin:0;font-family:'Segoe UI',Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:#5f6b7a;">{{ $labels['unsubscribe_text'] }} <a href="{{ $unsubscribeUrl }}" style="color:#12304f;text-decoration:underline;">{{ $labels['unsubscribe_link'] }}</a></p>
        </td>
    </tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
</table>
</body>
</html>
