<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
use MMAF\DataEngine\Services\Notifications\Auth;
use MMAF\DataEngine\Services\Notifications\Config;
use MMAF\DataEngine\Services\Notifications\Module;
use MMAF\DataEngine\Services\Notifications\Reminders;
use MMAF\DataEngine\Services\Notifications\Subscriptions;
use MMAF\DataEngine\Services\Notifications\Tokens;
// Template-scope variables are WordPress globals here. Never use names such as $page, $s or $post: get_header() resets them.
$mmaf_view=(string)get_query_var('mmaf_notification_page');$intent=(new Auth())->sanitize_intent(array('fighter_id'=>absint($_GET['fighter_id']??0),'return_to'=>(string)($_GET['return_to']??'')));if(!$intent['fighter_id']){$remembered=Module::read_intent_cookie();if($remembered){$intent=(new Auth())->sanitize_intent($remembered);}}
status_header(200);get_header();
?>
<main id="primary" class="mmaf-notification-page"><div class="mmaf-notification-card<?php echo 'account'===$mmaf_view?'':' mmaf-notification-card--narrow';?>">
<?php if(!Config::feature_enabled()): ?><h1>Notifications are coming soon</h1><p>This feature is currently available only to the staging test group.</p>
<?php elseif(in_array($mmaf_view,array('login','register'),true)): $mmaf_mode='register'===$mmaf_view?'register':(isset($_GET['forgot'])?'forgot':'login'); ?>
	<h1><?php echo esc_html(array('login'=>'Sign in','register'=>'Create your account','forgot'=>'Reset your password')[$mmaf_mode]); ?></h1>
	<p class="mmaf-auth__lead"><?php echo esc_html('forgot'===$mmaf_mode?'Enter the email address of your account and we will send you a link to set a new password.':($intent['fighter_id']?'Sign in to follow this fighter and get an email when their next fight is announced.':('register'===$mmaf_mode?'Follow fighters and get an email when their next fight is announced.':'Welcome back. Sign in with Google or with your email and password.'))); ?></p>
	<?php if(!empty($_GET['mmaf_error'])):?><div class="mmaf-alert mmaf-alert--error" role="alert"><?php echo esc_html(wp_unslash($_GET['mmaf_error']));?></div><?php endif;?>
	<?php if('forgot'!==$mmaf_mode):?>
	<div class="mmaf-google-login"><?php echo shortcode_exists('nextend_social_login')?do_shortcode('[nextend_social_login provider="google" redirect="'.str_replace(array('"',"'",'[',']'),array('%22','%27','%5B','%5D'),$intent['return_to']).'"]'):'<p class="mmaf-muted">Google sign-in will appear after Nextend Social Login is configured.</p>'; ?></div>
	<div class="mmaf-separator" role="separator"><span>or</span></div>
	<?php endif;?>
	<form data-mmaf-auth="<?php echo esc_attr($mmaf_mode);?>" class="mmaf-auth__form" novalidate>
		<label for="mmaf-auth-email">Email address</label>
		<input id="mmaf-auth-email" type="email" name="email" autocomplete="email" inputmode="email" autocapitalize="none" spellcheck="false" placeholder="you@example.com" aria-describedby="mmaf-auth-email-error" required>
		<p class="mmaf-auth__error" id="mmaf-auth-email-error" data-mmaf-auth-error="email" role="alert" hidden></p>
		<?php if('forgot'!==$mmaf_mode):?>
		<div class="mmaf-auth__row"><label for="mmaf-auth-password">Password</label><?php if('login'===$mmaf_mode):?><a class="mmaf-auth__forgot" href="<?php echo esc_url(add_query_arg('forgot','1',home_url('/login/')));?>">Forgot password?</a><?php endif;?></div>
		<div class="mmaf-auth__password"><input id="mmaf-auth-password" type="password" name="password" autocomplete="<?php echo 'register'===$mmaf_mode?'new-password':'current-password';?>" <?php echo 'register'===$mmaf_mode?'minlength="'.(int)Auth::PASSWORD_MIN.'" ':'';?>maxlength="<?php echo (int)Auth::PASSWORD_MAX;?>" aria-describedby="mmaf-auth-password-error<?php echo 'register'===$mmaf_mode?' mmaf-auth-password-hint':'';?>" required><button type="button" class="mmaf-auth__toggle" data-mmaf-password-toggle aria-controls="mmaf-auth-password" aria-pressed="false">Show</button></div>
		<?php if('register'===$mmaf_mode):?><p class="mmaf-auth__hint mmaf-auth__hint--start" id="mmaf-auth-password-hint">At least <?php echo (int)Auth::PASSWORD_MIN;?> characters.</p><?php endif;?>
		<p class="mmaf-auth__error" id="mmaf-auth-password-error" data-mmaf-auth-error="password" role="alert" hidden></p>
		<?php endif;?>
		<input type="hidden" name="fighter_id" value="<?php echo esc_attr((string)$intent['fighter_id']);?>"><input type="hidden" name="return_to" value="<?php echo esc_attr($intent['return_to']);?>">
		<button type="submit"><?php echo esc_html(array('login'=>'Sign in','register'=>'Create account','forgot'=>'Send reset link')[$mmaf_mode]);?></button>
		<?php if('register'===$mmaf_mode):?><p class="mmaf-auth__hint">We will email you a link to confirm your address. Your account is created when you open it.</p><?php endif;?>
		<p class="mmaf-auth__status" data-mmaf-auth-message role="status" aria-live="polite"></p>
	</form>
	<p class="mmaf-auth__switch"><?php if('forgot'===$mmaf_mode):?><a href="<?php echo esc_url(home_url('/login/'));?>">Back to sign in</a><?php else: echo 'register'===$mmaf_mode?'Already have an account?':'New here?';?> <a href="<?php echo esc_url(home_url('register'===$mmaf_mode?'/login/':'/register/'));?>"><?php echo 'register'===$mmaf_mode?'Sign in':'Create an account';?></a><?php endif;?></p>
<?php elseif('account'===$mmaf_view): $subscriptions_service=new Subscriptions();$subs=$subscriptions_service->listing(get_current_user_id());$upcoming=$subscriptions_service->upcoming(get_current_user_id());$rem=(new Reminders())->listing(get_current_user_id());$notification_repo=new \MMAF\DataEngine\Services\Notifications\Repository();$local_day=(new DateTimeImmutable('now',new DateTimeZone(Config::timezone(get_current_user_id()))))->format('Y-m-d');$next_send=$notification_repo->user_has_daily_message(get_current_user_id(),$local_day)?$notification_repo->next_local_nine_utc(get_current_user_id(),1):null; ?>
	<?php do_action( 'mmaf_account_nav', 'notifications' ); ?>
	<h1>Your notifications</h1><p>Manage followed fighters, reminders, timezone and sports email delivery.</p>
	<p class="mmaf-account-session"><span>Signed in as <?php echo esc_html(wp_get_current_user()->user_email);?></span> · <a href="<?php echo esc_url(wp_logout_url(home_url('/')));?>">Sign out</a></p>
	<?php if($next_send):?><div class="mmaf-alert">Today’s email slot has been used. New updates can be sent from <?php echo esc_html(wp_date('M j, H:i',strtotime($next_send.' UTC')));?> UTC.</div><?php endif;?>
	<section><h2>Followed fighters</h2><?php if(!$subs):?><p>You are not following any fighters yet.</p><?php else:?><?php $followable=array_flip($notification_repo->followable_ids(array_column($subs,'fighter_id')));?><ul class="mmaf-account-list"><?php foreach($subs as $sub):?><li><?php if($sub['profile_url']):?><a href="<?php echo esc_url($sub['profile_url']);?>"><?php echo esc_html($sub['display_name']);?></a><?php else:?><span><?php echo esc_html($sub['display_name']);?></span><?php endif;?><?php echo Module::button((int)$sub['fighter_id'],'Following','',isset($followable[(int)$sub['fighter_id']])?'':'keep');?></li><?php endforeach;?></ul><?php endif;?></section>
	<section><h2>Known upcoming fights</h2><?php if(!$upcoming):?><p>No upcoming fights are currently known for the fighters you follow.</p><?php else:?><ul class="mmaf-account-list"><?php foreach($upcoming as $fight): $can_remind=!in_array($fight['event_status'],array('cancelled','postponed'),true)&&Reminders::in_time((string)$fight['event_date'],$fight['event_datetime_utc']?:null,Config::timezone(get_current_user_id()));?><li><span><strong><?php echo esc_html($fight['fighter_a_name'].' vs '.$fight['fighter_b_name']);?></strong><br><?php echo esc_html($fight['event_title'].' · '.$fight['event_date']);?></span><?php if($can_remind):?><button type="button" data-mmaf-reminder="<?php echo esc_attr($fight['bout_id']);?>">Remind me</button><?php else:?><span class="mmaf-muted"><?php echo in_array($fight['event_status'],array('cancelled','postponed'),true)?'Reminder unavailable until a new date is confirmed.':'Too close to the fight for a reminder.';?></span><?php endif;?></li><?php endforeach;?></ul><?php endif;?></section>
	<section><h2>Active reminders</h2><?php if(!$rem):?><p>No active reminders.</p><?php else:?><ul class="mmaf-account-list"><?php foreach($rem as $r):?><li><span><?php echo esc_html($r['fighter_a_name'].' vs '.$r['fighter_b_name'].' · '.$r['event_date']);?></span><button type="button" data-mmaf-reminder-cancel="<?php echo esc_attr($r['bout_id']);?>">Cancel reminder</button></li><?php endforeach;?></ul><?php endif;?></section>
	<?php if ( \MMAF\DataEngine\Services\Push\Config::feature_enabled() ) : ?>
	<section id="push" class="mmaf-push" data-mmaf-push data-state="loading">
		<h2>Push notifications</h2>
		<p class="mmaf-muted">A short alert on your phone or computer when a fighter you follow gets a fight, the day before it, and an hour before the event starts. Nothing between 23:00 and 08:00 your time.</p>
		<div data-push-when="off" hidden><button type="button" data-mmaf-push-enable>Turn on for this device</button></div>
		<div data-push-when="on" hidden>
			<p class="mmaf-push__on">On for this device. <span data-mmaf-push-devices></span></p>
			<fieldset class="mmaf-push__prefs"><legend>What to send</legend>
				<label class="mmaf-checkbox"><input type="checkbox" data-mmaf-push-pref="fights" disabled> New fights and fights that are off</label>
				<label class="mmaf-checkbox"><input type="checkbox" data-mmaf-push-pref="reminders" disabled> Reminders before fights</label>
			</fieldset>
			<p class="mmaf-push__actions"><button type="button" class="mmaf-push__quiet" data-mmaf-push-test>Send a test</button><button type="button" class="mmaf-push__quiet" data-mmaf-push-disable>Turn off on this device</button></p>
		</div>
		<div data-push-when="ios-install" hidden>
			<p>On iPhone and iPad, alerts work once MMA Future is on your Home Screen:</p>
			<ol class="mmaf-push__steps"><li>Tap <strong>Share</strong> in Safari’s toolbar.</li><li>Choose <strong>Add to Home Screen</strong>.</li><li>Open MMA Future from the new icon, sign in, and come back to this page.</li></ol>
		</div>
		<p class="mmaf-muted" data-push-when="denied" hidden>Notifications are blocked for this site in your browser. Allow them in the browser’s site settings, then reload this page.</p>
		<p class="mmaf-muted" data-push-when="unsupported" hidden>This browser can’t show push notifications. Email notifications below still work.</p>
		<p data-mmaf-push-message role="status" aria-live="polite"></p>
	</section>
	<?php endif; ?>
	<section><h2>Email settings</h2><form data-mmaf-settings><label>Timezone <input name="timezone" value="<?php echo esc_attr(Config::timezone(get_current_user_id()));?>" list="mmaf-timezones" required></label><datalist id="mmaf-timezones"><option value="Europe/Belgrade"><option value="Europe/London"><option value="America/New_York"><option value="America/Los_Angeles"><option value="Asia/Tokyo"></datalist><label class="mmaf-checkbox"><input type="checkbox" name="enabled" <?php checked(Config::user_enabled(get_current_user_id()));?>> Receive sports email notifications</label><button type="submit">Save settings</button><p data-mmaf-settings-message aria-live="polite"></p></form></section>
	<section><h2>Password</h2><p class="mmaf-muted">Signed up with Google, or want a new password? We will email you a link to set one.</p><button type="button" data-mmaf-password-link>Email me a password link</button><p data-mmaf-password-message role="status" aria-live="polite"></p></section>
<?php elseif('notification-action'===$mmaf_view): $purpose=sanitize_key($_GET['purpose']??'');$token=sanitize_text_field(wp_unslash($_GET['token']??''));$row=$purpose&&$token?(new Tokens())->inspect($purpose,$token):null;$mmaf_fight=$row&&'reminder'===$purpose?(new Reminders())->bout_context((int)($row['payload']['bout_id']??0)):null; ?>
	<h1><?php echo esc_html(Module::action_title($purpose));?></h1>
	<?php $mmaf_account_link=$row&&in_array($purpose,array('register','password_reset'),true); // A weak password returns here with a message and the link still valid, so the form shows again below it. ?>
	<?php if(!empty($_GET['mmaf_notice'])):?><div class="mmaf-alert"><?php echo esc_html(wp_unslash($_GET['mmaf_notice']));?></div><?php elseif(!empty($_GET['mmaf_error'])):?><div class="mmaf-alert mmaf-alert--error" role="alert"><?php echo esc_html(wp_unslash($_GET['mmaf_error']));?></div><?php endif;?>
	<?php if(!empty($_GET['mmaf_notice'])||(!empty($_GET['mmaf_error'])&&!$mmaf_account_link)):?>
	<?php elseif($row&&'register'===$purpose):?>
		<p>Confirm that <strong><?php echo esc_html((string)$row['email']);?></strong> is your address. Your account is created when you press the button; opening this link alone does nothing.</p>
		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>" class="mmaf-auth__form"><input type="hidden" name="action" value="mmafc_register_confirm"><input type="hidden" name="token" value="<?php echo esc_attr($token);?>"><?php wp_nonce_field('mmafc_register_confirm');?><button type="submit">Create my account</button></form>
	<?php elseif($row&&'password_reset'===$purpose):?>
		<p>Choose a new password for <strong><?php echo esc_html((string)$row['email']);?></strong>. You will be signed in, and signed out everywhere else.</p>
		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>" class="mmaf-auth__form"><input type="hidden" name="action" value="mmafc_password_reset"><input type="hidden" name="token" value="<?php echo esc_attr($token);?>"><?php wp_nonce_field('mmafc_password_reset');?>
			<label for="mmaf-auth-password">New password</label>
			<div class="mmaf-auth__password"><input id="mmaf-auth-password" type="password" name="password" autocomplete="new-password" minlength="<?php echo (int)Auth::PASSWORD_MIN;?>" maxlength="<?php echo (int)Auth::PASSWORD_MAX;?>" aria-describedby="mmaf-auth-password-hint" required><button type="button" class="mmaf-auth__toggle" data-mmaf-password-toggle aria-controls="mmaf-auth-password" aria-pressed="false">Show</button></div>
			<p class="mmaf-auth__hint mmaf-auth__hint--start" id="mmaf-auth-password-hint">At least <?php echo (int)Auth::PASSWORD_MIN;?> characters.</p>
			<button type="submit">Save password and sign in</button>
		</form>
	<?php elseif($row):?><?php if($mmaf_fight):?><p class="mmaf-action-fight"><strong><?php echo esc_html($mmaf_fight['fighter_a_name'].' vs '.$mmaf_fight['fighter_b_name']);?></strong><br><?php echo esc_html(trim($mmaf_fight['event_title'].' · '.$mmaf_fight['event_date'],' ·'));?></p><?php endif;?><?php if($mmaf_fight):$mmaf_zone=Config::timezone((int)$row['user_id']);$mmaf_when=(new DateTimeImmutable(Reminders::schedule((string)$mmaf_fight['event_date'],$mmaf_fight['event_datetime_utc']?:null,$mmaf_zone),new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($mmaf_zone));?><p class="mmaf-muted">We will email you once, on <?php echo esc_html($mmaf_when->format('l, F j \\a\\t H:i T'));?><?php echo $mmaf_fight['event_datetime_utc']?' — 24 hours before the fight.':' — the day before; the start time is not confirmed yet.';?></p><?php endif;?><p><?php echo 'reminder'===$purpose?'Confirm that you want a reminder for this fight.':'Confirm that you want to stop all sports notifications and reminders.';?></p><form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><input type="hidden" name="action" value="mmafc_token_action"><input type="hidden" name="purpose" value="<?php echo esc_attr($purpose);?>"><input type="hidden" name="token" value="<?php echo esc_attr($token);?>"><?php wp_nonce_field('mmaf_token_action');?><button type="submit"><?php echo 'reminder'===$purpose?'Remind me':'Unsubscribe';?></button></form><?php else:?><div class="mmaf-alert mmaf-alert--error">This secure action link is invalid or expired.</div><?php endif;?>
	<p class="mmaf-action-links"><a href="<?php echo esc_url(home_url('/'));?>">Back to MMA Future</a> · <a href="<?php echo esc_url(home_url('/account/'));?>">Manage notifications</a></p>
<?php endif; ?>
</div></main>
<?php get_footer();
