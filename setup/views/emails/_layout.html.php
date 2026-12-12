<?php
//Wraps every HTML email. $body is the message's own HTML; every variable passed to send()
//is here too. Use inline styles: many email apps ignore <style>.
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo h($subject); ?></title>
</head>
<body style="margin:0;padding:0;background:#f4f4f2;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f2;">
<tr><td align="center" style="padding:32px 16px;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #dddddd;border-radius:8px;">
		<tr><td style="padding:24px 32px;font:16px/1.5 -apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#1f2421;">
			<?php echo $body; ?>
		</td></tr>
	</table>
</td></tr>
</table>
</body>
</html>
