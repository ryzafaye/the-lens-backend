<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New Reader Feedback — The Lens Publication</title>
</head>
<body style="margin:0; padding:0; background-color:#f6f3f4; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif; color:#1c1917;">
    @php
        $recipientName = $recipient?->full_name ?: 'Editorial Officer';
        $senderName = trim((string) ($feedback->name ?? '')) ?: 'Anonymous Reader';
        $senderEmail = trim((string) ($feedback->email ?? '')) ?: 'Not provided';
        $subjectText = trim((string) ($feedback->subject ?? '')) ?: 'General Feedback';
        $submittedAt = $feedback->created_at
            ? $feedback->created_at->copy()->setTimezone('Asia/Manila')->format('M d, Y · g:i A') . ' PHT'
            : now('Asia/Manila')->format('M d, Y · g:i A') . ' PHT';
    @endphp
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f6f3f4; padding:28px 14px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:580px; background-color:#ffffff; border:1px solid #e7dfe2; border-radius:14px; overflow:hidden;">
                    <tr>
                        <td style="background-color:#5c0a18; padding:24px 28px; text-align:left;">
                            <p style="margin:0 0 6px 0; font-size:11px; font-weight:700; letter-spacing:0.12em; text-transform:uppercase; color:#f3cdd6;">
                                THE LENS PUBLICATION &bull; FEEDBACK TO THE EDITOR
                            </p>
                            <h1 style="margin:0; font-family:Georgia, 'Times New Roman', serif; font-size:20px; font-weight:700; color:#ffffff; line-height:1.3;">
                                New Reader Feedback Received
                            </h1>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:26px 28px 22px 28px; font-size:14px; line-height:1.6; color:#292524;">
                            <p style="margin:0 0 14px 0;">
                                Hello <strong>{{ $recipientName }}</strong>,
                            </p>
                            <p style="margin:0 0 16px 0; color:#44403c;">
                                Someone submitted new feedback on the public website:
                            </p>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e7dfe2; border-radius:10px; background-color:#faf8f9; margin-bottom:16px;">
                                <tr>
                                    <td style="padding:14px 16px; font-size:13px; color:#44403c;">
                                        <div style="margin-bottom:6px;"><strong>From:</strong> {{ $senderName }} ({{ $senderEmail }})</div>
                                        <div style="margin-bottom:6px;"><strong>Subject:</strong> {{ $subjectText }}</div>
                                        <div><strong>Submitted:</strong> {{ $submittedAt }}</div>
                                    </td>
                                </tr>
                            </table>

                            <div style="border-left:3px solid #5c0a18; background-color:#ffffff; border-top:1px solid #efe7ea; border-right:1px solid #efe7ea; border-bottom:1px solid #efe7ea; border-radius:0 8px 8px 0; padding:14px 16px; margin-bottom:22px; font-size:14px; color:#1c1917; white-space:pre-line;">{{ $feedback->message }}</div>

                            <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td style="border-radius:8px; background-color:#5c0a18;">
                                        <a href="{{ $inboxUrl }}" target="_blank" rel="noopener noreferrer"
                                           style="display:inline-block; padding:11px 22px; font-size:13px; font-weight:700; color:#ffffff; text-decoration:none;">
                                            Open Feedback Inbox
                                        </a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:14px 28px; background-color:#faf8f9; border-top:1px solid #efe7ea; font-size:11px; color:#78716c; text-align:center;">
                            Sent automatically to authorized Feedback to the Editor officers (President, EVP, EIC, AEIC).
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
