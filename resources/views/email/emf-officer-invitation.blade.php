<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional //EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Activate your Manifest Checker account</title>
</head>
<body style="margin:0;padding:0;background-color:#F0F4F8;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;color:#1A2233;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#F0F4F8;padding:32px 0;">
    <tbody>
    <tr>
        <td align="center">
            <table width="540" cellpadding="0" cellspacing="0" border="0" style="width:540px;max-width:100%;background-color:#FFFFFF;border-radius:12px;overflow:hidden;box-shadow:0 4px 24px rgba(6,72,90,0.13);">
                <tr>
                    <td style="background-color:#06485A;padding:28px 32px;">
                        <p style="margin:0;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#9FC3CE;">NTEM Manifest Checker</p>
                        <h1 style="margin:8px 0 0;font-size:22px;line-height:1.3;color:#FFFFFF;">Your officer account is ready</h1>
                    </td>
                </tr>
                <tr>
                    <td style="padding:32px;">
                        <p style="margin:0 0 16px;font-size:15px;line-height:1.6;">Hello {{ $name }},</p>
                        <p style="margin:0 0 16px;font-size:15px;line-height:1.6;">
                            An officer account has been created for you on the NTEM Manifest Checker.
                            Set your password to activate the account and sign in.
                        </p>

                        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0;background-color:#F5F9FA;border:1px solid #DCE8EB;border-radius:8px;">
                            <tr>
                                <td style="padding:16px 20px;font-size:13px;color:#5B6B72;width:34%;">Service number</td>
                                <td style="padding:16px 20px;font-size:15px;font-weight:bold;color:#06485A;">{{ $serviceNumber }}</td>
                            </tr>
                            <tr>
                                <td style="padding:0 20px 16px;font-size:13px;color:#5B6B72;">Role</td>
                                <td style="padding:0 20px 16px;font-size:15px;color:#06485A;">{{ $roleLabel }}</td>
                            </tr>
                            <tr>
                                <td style="padding:0 20px 16px;font-size:13px;color:#5B6B72;">Link expires</td>
                                <td style="padding:0 20px 16px;font-size:15px;color:#06485A;">{{ $expiresAt }}</td>
                            </tr>
                        </table>

                        <p style="margin:0 0 24px;font-size:15px;line-height:1.6;">
                            <a href="{{ $activationUrl }}" style="display:inline-block;background-color:#08D786;color:#06251A;font-weight:bold;text-decoration:none;padding:12px 22px;border-radius:8px;">Activate my account</a>
                        </p>

                        <p style="margin:0 0 12px;font-size:14px;line-height:1.6;color:#3C4A5E;">
                            <strong>Keep this email safe.</strong> This link gives access to restricted manifest and
                            enforcement data. Do not share it with anyone.
                        </p>
                        <p style="margin:0 0 12px;font-size:14px;line-height:1.6;color:#3C4A5E;">
                            If the button does not work, copy this address into your browser:<br>
                            <span style="word-break:break-all;color:#06485A;">{{ $activationUrl }}</span>
                        </p>
                        <p style="margin:0 0 12px;font-size:14px;line-height:1.6;color:#3C4A5E;">
                            If you were not expecting this email, contact your state commander so the account can be
                            disabled.
                        </p>

                        <p style="margin:24px 0 0;font-size:13px;line-height:1.6;color:#7A8799;">
                            NTEM Manifest Checker<br>
                            Nigeria Police Force
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    </tbody>
</table>
</body>
</html>
