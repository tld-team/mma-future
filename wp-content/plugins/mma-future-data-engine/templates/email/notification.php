<?php
/**
 * Fighter notification email. Rendered by EmailComposer with a prepared $m view model.
 *
 * Email clients ignore stylesheets and most layout CSS, so this is nested tables with inline styles,
 * square pre-cropped photos (Outlook ignores object-fit) and buttons built from a coloured table cell.
 * Everything reads from the left edge: one event per card, a date sheet beside its title, and links that say where they go.
 * One fight gets the full layout (both fighters, one main button); several fights get one compact row each.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$font  = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
$blue  = '#0047a8';
$ink   = '#0f172a';
$muted = '#64748b';
$line  = '#e2e8f0';

$name = static function( array $fighter, int $size ) use ( $font, $blue, $ink ): string {
	$style = $font . 'font-size:' . $size . 'px;line-height:' . ( $size + 6 ) . 'px;font-weight:' . ( $fighter['followed'] ? 700 : 600 ) . ';';
	return $fighter['url']
		? '<a href="' . esc_url( $fighter['url'] ) . '" style="' . $style . 'color:' . $blue . ';text-decoration:none;">' . esc_html( $fighter['name'] ) . '</a>'
		: '<span style="' . $style . 'color:' . $ink . ';">' . esc_html( $fighter['name'] ) . '</span>';
};
$avatar = static function( array $fighter ) use ( $font ): string {
	return $fighter['photo']
		? '<img src="' . esc_url( $fighter['photo'] ) . '" width="40" height="40" alt="" style="display:block;width:40px;height:40px;border-radius:20px;border:0;">'
		: '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td width="40" height="40" align="center" valign="middle" bgcolor="#e2e8f0" style="width:40px;height:40px;border-radius:20px;' . $font . 'font-size:14px;font-weight:700;color:#475569;">' . esc_html( $fighter['initials'] ) . '</td></tr></table>';
};
$pill = static function( string $label, bool $alert ) use ( $font ): string {
	return '<span style="display:inline-block;' . $font . 'font-size:11px;line-height:16px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;padding:2px 8px;border-radius:9px;margin:0 4px 6px 0;' . ( $alert ? 'background:#fee2e2;color:#991b1b;' : 'background:#e8f0fb;color:#0047a8;' ) . '">' . esc_html( $label ) . '</span>';
};
$button = static function( string $url, string $label, bool $primary, bool $full ) use ( $font, $blue ): string {
	$cell = $primary ? 'bgcolor="' . $blue . '" style="border-radius:8px;"' : 'bgcolor="#ffffff" style="border-radius:8px;border:1px solid ' . $blue . ';"';
	$size = $full ? 'display:block;padding:13px 20px;font-size:15px;line-height:20px;' : 'display:inline-block;padding:8px 12px;font-size:13px;line-height:18px;white-space:nowrap;';
	return '<table role="presentation" cellpadding="0" cellspacing="0" border="0"' . ( $full ? ' width="100%"' : ' align="right"' ) . '><tr><td align="center" ' . $cell . '><a href="' . esc_url( $url ) . '" style="' . $size . $font . 'font-weight:700;text-decoration:none;color:' . ( $primary ? '#ffffff' : $blue ) . ';">' . esc_html( $label ) . '</a></td></tr></table>';
};
$arrow = static function( string $url, string $label, int $size ) use ( $font, $blue ): string {
	return '<a href="' . esc_url( $url ) . '" style="' . $font . 'font-size:' . $size . 'px;line-height:20px;font-weight:600;color:' . $blue . ';text-decoration:none;">' . esc_html( $label ) . '&nbsp;&rarr;</a>';
};
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title><?php echo esc_html( $m['subject'] ); ?></title>
<style>@media only screen and (max-width:480px){.mmaf-pad{padding-left:16px!important;padding-right:16px!important}.mmaf-h1{font-size:20px!important;line-height:26px!important}.mmaf-card{padding-left:12px!important;padding-right:12px!important}}</style>
</head>
<body style="margin:0;padding:0;background:#eef2f7;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#eef2f7;font-size:1px;line-height:1px;"><?php echo esc_html( $m['preheader'] ); ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#eef2f7" style="background:#eef2f7;">
<tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;">

<tr><td class="mmaf-pad" align="left" bgcolor="#0b1220" style="background:#0b1220;border-radius:12px 12px 0 0;padding:14px 28px;">
	<a href="<?php echo esc_url( $m['home_url'] ); ?>" style="text-decoration:none;">
	<?php if ( $m['logo_url'] ) : ?>
		<img src="<?php echo esc_url( $m['logo_url'] ); ?>" width="58" height="40" alt="MMA Future" style="display:block;width:58px;height:40px;border:0;<?php echo $font; ?>font-size:16px;font-weight:800;color:#ffffff;">
	<?php else : ?>
		<span style="<?php echo $font; ?>font-size:18px;font-weight:800;letter-spacing:1px;color:#ffffff;">MMA FUTURE</span>
	<?php endif; ?>
	</a>
</td></tr>

<tr><td class="mmaf-pad" align="left" bgcolor="#ffffff" style="background:#ffffff;padding:28px 28px 20px;">
	<div style="<?php echo $font; ?>font-size:12px;line-height:16px;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:<?php echo $blue; ?>;"><?php echo esc_html( $m['eyebrow'] ); ?></div>
	<h1 class="mmaf-h1" style="margin:6px 0 8px;<?php echo $font; ?>font-size:24px;line-height:30px;font-weight:800;color:<?php echo $ink; ?>;"><?php echo esc_html( $m['headline'] ); ?></h1>
	<p style="margin:0;<?php echo $font; ?>font-size:15px;line-height:22px;color:#475569;"><?php echo esc_html( $m['intro'] ); ?></p>
</td></tr>

<?php foreach ( $m['events'] as $event ) : ?>
<tr><td class="mmaf-pad" bgcolor="#ffffff" style="background:#ffffff;padding:0 28px 16px;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid <?php echo $line; ?>;border-radius:10px;border-collapse:separate;">
	<tr><td class="mmaf-card" bgcolor="#f8fafc" style="background:#f8fafc;border-radius:10px 10px 0 0;padding:14px 16px;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
			<td width="48" valign="top" style="width:48px;">
				<table role="presentation" width="48" cellpadding="0" cellspacing="0" border="0" style="border:1px solid <?php echo $line; ?>;border-radius:8px;border-collapse:separate;"><tr><td align="center" bgcolor="#ffffff" style="background:#ffffff;border-radius:8px;padding:5px 0 4px;">
					<div style="<?php echo $font; ?>font-size:11px;line-height:13px;font-weight:700;text-transform:uppercase;color:#e73439;"><?php echo esc_html( $event['month'] ); ?></div>
					<div style="<?php echo $font; ?>font-size:20px;line-height:24px;font-weight:800;color:<?php echo $ink; ?>;"><?php echo esc_html( $event['day'] ); ?></div>
				</td></tr></table>
			</td>
			<td valign="top" style="padding-left:14px;">
				<?php if ( $event['promotion'] ) : ?><div style="<?php echo $font; ?>font-size:11px;line-height:16px;font-weight:700;letter-spacing:.8px;text-transform:uppercase;color:<?php echo $muted; ?>;"><?php echo esc_html( $event['promotion'] ); ?></div><?php endif; ?>
				<div style="<?php echo $font; ?>font-size:17px;line-height:23px;font-weight:700;"><a href="<?php echo esc_url( $event['url'] ); ?>" style="color:<?php echo $blue; ?>;text-decoration:none;"><?php echo esc_html( $event['title'] ); ?></a></div>
				<?php if ( $event['state'] ) : // The old date is kept, struck through, so the reader can tell which event this was. ?>
				<div style="<?php echo $font; ?>font-size:13px;line-height:19px;font-weight:700;color:#991b1b;padding-top:4px;"><?php echo esc_html( $event['state_label'] ); ?></div>
				<div style="<?php echo $font; ?>font-size:13px;line-height:19px;color:#94a3b8;text-decoration:line-through;"><s><?php echo esc_html( $event['when'] ); ?></s></div>
				<?php else : ?>
				<div style="<?php echo $font; ?>font-size:13px;line-height:19px;color:<?php echo $ink; ?>;padding-top:4px;"><?php echo esc_html( $event['when'] ); ?></div>
				<?php endif; ?>
				<?php if ( $event['where'] ) : ?><div style="<?php echo $font; ?>font-size:13px;line-height:19px;color:<?php echo $muted; ?>;"><?php echo 'cancelled' === $event['state'] ? '<s style="color:#94a3b8;">' . esc_html( $event['where'] ) . '</s>' : esc_html( $event['where'] ); ?></div><?php endif; ?>
			</td>
		</tr></table>
	</td></tr>

	<?php if ( $m['single'] ) : $bout = $event['bouts'][0]; ?>
	<tr><td class="mmaf-card" style="border-top:1px solid <?php echo $line; ?>;padding:16px 16px 18px;">
		<?php if ( $m['show_labels'] ) : ?><div><?php foreach ( $bout['labels'] as $label ) { echo $pill( $label, $bout['alert'] ); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div><?php endif; ?>
		<?php foreach ( array( $bout['a'], $bout['b'] ) as $index => $fighter ) : ?>
		<?php if ( 1 === $index ) : ?><div style="<?php echo $font; ?>font-size:12px;line-height:16px;font-weight:700;letter-spacing:1px;color:#94a3b8;padding:4px 0 4px 52px;">VS</div><?php endif; ?>
		<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
			<td width="40" valign="middle" style="width:40px;"><?php echo $avatar( $fighter ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
			<td valign="middle" style="padding-left:12px;"><?php echo $name( $fighter, 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php if ( $fighter['followed'] ) : ?>&nbsp;&nbsp;<span style="display:inline-block;<?php echo $font; ?>font-size:11px;line-height:16px;font-weight:700;color:<?php echo $blue; ?>;background:#e8f0fb;border-radius:9px;padding:1px 8px;">You follow</span><?php endif; ?></td>
		</tr></table>
		<?php endforeach; ?>
		<?php if ( $bout['weight_class'] ) : ?><div style="<?php echo $font; ?>font-size:13px;line-height:18px;color:<?php echo $muted; ?>;padding:10px 0 0 52px;"><?php echo esc_html( $bout['weight_class'] ); ?></div><?php endif; ?>
		<?php if ( $bout['note'] ) : ?><div style="<?php echo $font; ?>font-size:14px;line-height:20px;color:#334155;padding-top:12px;"><?php echo esc_html( $bout['note'] ); ?></div><?php endif; ?>
		<?php if ( $bout['remind_url'] ) : ?>
		<div style="padding-top:18px;"><?php echo $button( $bout['remind_url'], $bout['remind_label'], true, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
		<div style="text-align:center;<?php echo $font; ?>font-size:12px;line-height:18px;color:#94a3b8;padding-top:6px;">One extra email before the fight. Nothing else.</div>
		<div style="text-align:center;padding-top:14px;"><?php echo $arrow( $event['url'], 'View event and full card', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
		<?php else : ?>
		<div style="padding-top:18px;"><?php echo $button( $event['url'], 'View event and full card', false, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
		<?php endif; ?>
	</td></tr>
	<?php else : ?>
	<?php foreach ( $event['bouts'] as $bout ) : ?>
	<tr><td class="mmaf-card" style="border-top:1px solid <?php echo $line; ?>;padding:12px 16px;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
			<td valign="middle">
				<?php if ( $m['show_labels'] ) : ?><div><?php foreach ( $bout['labels'] as $label ) { echo $pill( $label, $bout['alert'] ); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div><?php endif; ?>
				<div style="<?php echo $font; ?>font-size:15px;line-height:21px;color:#94a3b8;"><?php echo $name( $bout['a'], 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <span style="font-size:12px;font-weight:700;">vs</span> <?php echo $name( $bout['b'], 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
				<?php if ( $bout['weight_class'] ) : ?><div style="<?php echo $font; ?>font-size:13px;line-height:18px;color:<?php echo $muted; ?>;padding-top:2px;"><?php echo esc_html( $bout['weight_class'] ); ?></div><?php endif; ?>
				<?php if ( $bout['note'] ) : ?><div style="<?php echo $font; ?>font-size:13px;line-height:19px;color:#334155;padding-top:4px;"><?php echo esc_html( $bout['note'] ); ?></div><?php endif; ?>
			</td>
			<?php if ( $bout['remind_url'] ) : ?><td width="112" valign="middle" align="right" style="width:112px;padding-left:12px;"><?php echo $button( $bout['remind_url'], 'Remind me', false, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td><?php endif; ?>
		</tr></table>
	</td></tr>
	<?php endforeach; ?>
	<tr><td class="mmaf-card" style="border-top:1px solid <?php echo $line; ?>;padding:10px 16px 12px;"><?php echo $arrow( $event['url'], 'View event and full card', 13 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td></tr>
	<?php endif; ?>
	</table>
</td></tr>
<?php endforeach; ?>

<tr><td class="mmaf-pad" align="left" bgcolor="#ffffff" style="background:#ffffff;padding:<?php echo $m['single'] ? '4px 28px 12px' : '4px 28px 24px'; ?>;">
	<?php if ( ! empty( $m['links'] ) ) { foreach ( $m['links'] as $link ) { echo '<div style="margin:0 0 8px;">' . $arrow( $link['url'], $link['label'], 14 ) . '</div>'; } } elseif ( ! $m['single'] ) { echo $arrow( $m['calendar_url'], 'Open the fight calendar', 14 ); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</td></tr>

<tr><td class="mmaf-pad" align="left" bgcolor="#f8fafc" style="background:#f8fafc;border-top:1px solid <?php echo $line; ?>;border-radius:0 0 12px 12px;padding:18px 28px 22px;">
	<p style="margin:0 0 6px;<?php echo $font; ?>font-size:12px;line-height:18px;color:<?php echo $muted; ?>;"><?php echo esc_html( $m['reason'] ); ?></p>
	<p style="margin:0;<?php echo $font; ?>font-size:12px;line-height:18px;color:<?php echo $muted; ?>;">
		<a href="<?php echo esc_url( $m['account_url'] ); ?>" style="color:<?php echo $blue; ?>;text-decoration:underline;">Manage notifications</a>
		&nbsp;&middot;&nbsp;
		<a href="<?php echo esc_url( $m['unsubscribe_url'] ); ?>" style="color:<?php echo $blue; ?>;text-decoration:underline;">Unsubscribe</a>
	</p>
</td></tr>

</table>
</td></tr>
</table>
</body>
</html>
