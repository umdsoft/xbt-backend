{{--
    Outreach letter — HTML part (docs/outreach/PLAN-send.md §7a).

    Rules for this template:
    - every value is escaped with {{ }}; the only {!! !!} output is $paragraphs,
      which LetterBody has already escaped piece by piece (untrusted AI text);
    - tables + inline styles; the one <style> rule only narrows the side padding
      on phones. No web fonts, scripts, remote images or tracking;
    - centred four ways so webmail sanitisers (Roundcube, Gmail) and Outlook
      agree: <center>, align="center" on the outer and inner tables,
      width="600" on the inner table, and an MSO ghost table;
    - the signature shows only configured identity fields — never a placeholder.
    Changing this file does not require re-approving letters: the approval hash
    covers subject + body only.
--}}
@php
    // Unquoted family names (valid CSS) so {{ }} escaping leaves the style attributes untouched.
    $sans = 'font-family:Segoe UI,Helvetica,Arial,sans-serif;';
    $serif = 'font-family:Georgia,Times New Roman,Times,serif;';
    $contact = array_values(array_filter([$contactEmail !== '' ? 'email' : null, $identity['phone'] !== '' ? 'phone' : null, $identity['website'] !== '' ? 'website' : null]));
@endphp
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
<style>
@media only screen and (max-width: 620px) {
  .xz-pad { padding-left: 24px !important; padding-right: 24px !important; }
  .xz-outer { padding-left: 0 !important; padding-right: 0 !important; }
}
</style>
</head>
<body style="margin:0;padding:0;width:100%;background-color:#f1f3f6;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
<center style="width:100%;background-color:#f1f3f6;">
<div style="display:none;max-height:0;max-width:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;">{{ $preheader }}</div>
<table role="presentation" width="100%" align="center" cellpadding="0" cellspacing="0" border="0" bgcolor="#f1f3f6" style="width:100%;background-color:#f1f3f6;border-collapse:collapse;">
<tr>
<td align="center" class="xz-outer" style="padding:32px 12px 32px 12px;">
<!--[if mso]><table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td width="600"><![endif]-->
<table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;margin:0 auto;border-collapse:collapse;">
<tr>
<td align="left" bgcolor="#ffffff" style="background-color:#ffffff;border:1px solid #dde2e8;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;">
        {{-- Letterhead --}}
        <tr>
            <td class="xz-pad" style="padding:36px 40px 0 40px;">
                <div style="{{ $sans }}font-size:11px;line-height:16px;letter-spacing:2px;text-transform:uppercase;color:#8a6d2f;">{{ $labels['country'] }}</div>
                <div style="{{ $serif }}font-size:24px;line-height:32px;color:#1b2f4b;padding-top:6px;">{{ $identity['organization'] }}</div>
@if ($identity['office'] !== '')
                <div style="{{ $sans }}font-size:14px;line-height:20px;color:#5b6674;padding-top:2px;">{{ $identity['office'] }}</div>
@endif
            </td>
        </tr>
        <tr>
            <td class="xz-pad" style="padding:20px 40px 0 40px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;">
                    <tr><td height="2" bgcolor="#b8913a" style="height:2px;line-height:2px;font-size:2px;background-color:#b8913a;mso-line-height-rule:exactly;">&nbsp;</td></tr>
                </table>
            </td>
        </tr>
        {{-- Letter body (approved text) --}}
        <tr>
            <td class="xz-pad" style="padding:32px 40px 8px 40px;{{ $sans }}font-size:16px;line-height:26px;color:#2b3440;word-wrap:break-word;overflow-wrap:break-word;">
@foreach ($paragraphs as $paragraph)
                <p style="margin:0 0 16px 0;{{ $sans }}font-size:16px;line-height:26px;color:#2b3440;">{!! $paragraph !!}</p>
@endforeach
            </td>
        </tr>
        {{-- Signature: configured fields only (SPEC §4.3) --}}
        <tr>
            <td class="xz-pad" style="padding:12px 40px 40px 40px;{{ $sans }}font-size:14px;line-height:22px;color:#4a5563;">
@if ($identity['name'] !== '')
                <div style="font-size:16px;line-height:24px;font-weight:bold;color:#1b2f4b;">{{ $identity['name'] }}</div>
@endif
@if ($identity['title'] !== '')
                <div>{{ $identity['title'] }}</div>
@endif
                <div>{{ $identity['organization'] }}</div>
@if ($contact !== [])
                <div style="padding-top:6px;">
@foreach ($contact as $i => $kind)
@if ($i > 0)<span style="color:#9aa3ad;">&nbsp;·&nbsp;</span>@endif
@if ($kind === 'email')<a href="mailto:{{ $contactEmail }}" style="color:#1a4f8b;text-decoration:none;">{{ $contactEmail }}</a>@endif
@if ($kind === 'phone')<span style="white-space:nowrap;">{{ $identity['phone'] }}</span>@endif
@if ($kind === 'website')<a href="{{ $identity['website'] }}" style="color:#1a4f8b;text-decoration:none;">{{ $websiteLabel }}</a>@endif
@endforeach
                </div>
@endif
            </td>
        </tr>
    </table>
</td>
</tr>
{{-- Footer: organization and address, why this letter, one-click opt-out (same URL as List-Unsubscribe) --}}
<tr>
<td align="center" class="xz-pad" style="padding:24px 40px 8px 40px;{{ $sans }}font-size:12px;line-height:18px;color:#6b7480;text-align:center;">
    <p style="margin:0 0 6px 0;{{ $sans }}font-size:12px;line-height:18px;color:#6b7480;text-align:center;">{{ $identity['organization'] }} · {{ $identity['address'] }}</p>
    <p style="margin:0 0 6px 0;{{ $sans }}font-size:12px;line-height:18px;color:#6b7480;text-align:center;">{{ $labels['why'] }}</p>
    <p style="margin:0;{{ $sans }}font-size:12px;line-height:18px;color:#6b7480;text-align:center;">{{ $labels['unsubscribe_text'] }} <a href="{{ $unsubscribeUrl }}" style="color:#1b2f4b;text-decoration:underline;">{{ $labels['unsubscribe_link'] }}</a></p>
</td>
</tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
</table>
</center>
</body>
</html>
