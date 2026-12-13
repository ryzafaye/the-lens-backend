<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Welcome to The Lens Publication</title>
</head>
<body style="margin:0;padding:0;background-color:#f6f1f3;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#1f191c;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:580px;background-color:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e6d5dc;box-shadow:0 8px 24px rgba(87,21,37,0.08);">
                    <tr>
                        <td style="background-color:#571525;padding:24px 28px;color:#ffffff;">
                            <div style="font-size:11px;letter-spacing:0.14em;text-transform:uppercase;color:#f3cfd9;font-weight:700;margin-bottom:6px;">
                                The Lens Publication · PUP Biñan Campus
                            </div>
                            <h1 style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:22px;line-height:1.3;font-weight:700;color:#ffffff;">
                                Welcome to The Lens Portal
                            </h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px;">
                            <p style="margin:0 0 14px;font-size:15px;line-height:1.6;">
                                Hello <strong>{{ $account->full_name }}</strong>,
                            </p>
                            <p style="margin:0 0 18px;font-size:14px;line-height:1.65;color:#473b40;">
                                Your official editorial portal account as <strong>{{ $roleName }}</strong> has been created. You can sign in using your Student Number and temporary password below:
                            </p>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#fbf6f8;border:1px solid #e7d4dc;border-radius:10px;margin:0 0 20px;">
                                <tr>
                                    <td style="padding:16px 18px;">
                                        <div style="font-size:12px;color:#7c6d73;text-transform:uppercase;letter-spacing:0.06em;font-weight:700;margin-bottom:4px;">Student Number (Login ID)</div>
                                        <div style="font-size:16px;font-weight:700;color:#2b1019;font-family:Consolas,'Courier New',monospace;margin-bottom:12px;">{{ $account->student_number }}</div>
                                        <div style="font-size:12px;color:#7c6d73;text-transform:uppercase;letter-spacing:0.06em;font-weight:700;margin-bottom:4px;">Initial Password</div>
                                        <div style="font-size:16px;font-weight:700;color:#571525;font-family:Consolas,'Courier New',monospace;">{{ $initialPassword }}</div>
                                    </td>
                                </tr>
                            </table>

                            <div style="background-color:#fff8eb;border:1px solid #f4d6a0;border-left:4px solid #b45309;border-radius:8px;padding:12px 14px;margin:0 0 24px;font-size:13px;line-height:1.55;color:#78350f;">
                                <strong>Security Reminder:</strong> Please change your default password on your first login. During first-login onboarding, you may also link a personal email and choose your preferred notification email address.
                            </div>

                            <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 auto 18px;">
                                <tr>
                                    <td align="center" style="border-radius:8px;background-color:#700f2b;">
                                        <a href="{{ $loginUrl }}" target="_blank" rel="noopener noreferrer" style="display:inline-block;padding:13px 26px;font-size:14px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:8px;">
                                            Log In to Your Account
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:0;font-size:12px;line-height:1.6;color:#7c6d73;text-align:center;">
                                If the button does not work, copy and paste this link into your browser:<br>
                                <a href="{{ $loginUrl }}" style="color:#700f2b;word-break:break-all;">{{ $loginUrl }}</a>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:16px 28px;background-color:#faf6f7;border-top:1px solid #efe3e7;font-size:12px;color:#7c6d73;text-align:center;">
                            The Lens — Official Student Publication of PUP Biñan Campus · Basta Lente, Abante!
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
