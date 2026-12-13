<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $headlineText }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f6f1f3;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#1f191c;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:580px;background-color:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e6d5dc;">
                    <tr>
                        <td style="background-color:#571525;padding:22px 28px;color:#ffffff;">
                            <div style="font-size:11px;letter-spacing:0.12em;text-transform:uppercase;color:#f3cfd9;font-weight:700;margin-bottom:6px;">
                                The Lens Editorial Notification · {{ $badgeText }}
                            </div>
                            <h1 style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:20px;line-height:1.35;color:#ffffff;">
                                {{ $headlineText }}
                            </h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:26px 28px;">
                            <p style="margin:0 0 12px;font-size:15px;">Hello <strong>{{ $recipient->full_name }}</strong>,</p>
                            <p style="margin:0 0 18px;font-size:14px;line-height:1.65;color:#473b40;">
                                {{ $bodyMessage }}
                            </p>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#fbf6f8;border:1px solid #e7d4dc;border-radius:10px;margin:0 0 18px;">
                                <tr>
                                    <td style="padding:14px 16px;">
                                        <div style="font-size:11px;color:#7c6d73;text-transform:uppercase;letter-spacing:0.06em;font-weight:700;margin-bottom:4px;">Article Title</div>
                                        <div style="font-size:15px;font-weight:700;color:#2b1019;">{{ $article->title }}</div>
                                        @if($article->category?->name)
                                            <div style="font-size:12px;color:#7c6d73;margin-top:6px;">Section: <strong>{{ $article->category->name }}</strong></div>
                                        @endif
                                    </td>
                                </tr>
                            </table>

                            @if($eventType === 'needs_revision' && !empty($remarks))
                                <div style="background-color:#fff8eb;border:1px solid #f4d6a0;border-left:4px solid #b45309;border-radius:8px;padding:12px 14px;margin:0 0 22px;font-size:13px;line-height:1.6;color:#78350f;">
                                    <div style="font-weight:700;margin-bottom:4px;">Officer Revision Remarks:</div>
                                    <div>{{ $remarks }}</div>
                                </div>
                            @endif

                            <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 auto 14px;">
                                <tr>
                                    <td align="center" style="border-radius:8px;background-color:#700f2b;">
                                        <a href="{{ $actionUrl }}" target="_blank" rel="noopener noreferrer" style="display:inline-block;padding:12px 24px;font-size:14px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:8px;">
                                            {{ $actionLabel }}
                                        </a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:14px 28px;background-color:#faf6f7;border-top:1px solid #efe3e7;font-size:12px;color:#7c6d73;text-align:center;">
                            The Lens Publication — PUP Biñan Campus · Manage your notification email preference in Profile Settings.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
