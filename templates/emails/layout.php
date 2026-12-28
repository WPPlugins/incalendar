<?php
/**
 * Email layout: the frame the HTML of every registration email sits in, styled
 * inline, as email programs read no stylesheet.
 *
 * To customize, copy this file to {your-theme}/incalendar/emails/layout.php and edit the
 * copy. Each email's own part is a template beside it (confirmation.php,
 * cancellation.php, notice.php), and its plain-text twin is the same name ending
 * in -text. An add-on may add sections to an email, and emails of its own.
 *
 * @var array $args {
 *     @type string $subject   The email's subject, plain text.
 *     @type string $body      The HTML of the email's own template, escaped there.
 *     @type string $site_name The site's name, plain text.
 *     @type string $site_url  The site's address.
 * }
 *
 * @package InCalendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$incalendar_font = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', get_locale() ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $args['subject'] ); ?></title>
</head>
<body style="margin:0;padding:0;background-color:#f4f5f7;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f5f7;">
		<tr>
			<td align="center" style="padding:24px 12px;">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background-color:#ffffff;border:1px solid #dcdcde;border-radius:8px;">
					<tr>
						<td style="<?php echo esc_attr( $incalendar_font ); ?>padding:32px 28px;font-size:16px;line-height:1.5;color:#1d2327;text-align:left;">
							<?php echo $args['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the email's own template. ?>
						</td>
					</tr>
				</table>
				<p style="<?php echo esc_attr( $incalendar_font ); ?>margin:16px 0 0;font-size:13px;line-height:1.5;color:#646970;">
					<a href="<?php echo esc_url( $args['site_url'] ); ?>" style="color:#646970;"><?php echo esc_html( $args['site_name'] ); ?></a>
				</p>
			</td>
		</tr>
	</table>
</body>
</html>
