<?php
/** @var string $assetBase */
/** @var string $title */
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex">
  <meta name="sneeze-route" content="<?= htmlspecialchars($routePrefix ?? '') ?>">
  <title>Reset password — <?= htmlspecialchars($title) ?></title>
  <?php require __DIR__ . '/partials/favicon.php'; ?>
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/tokens.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/base.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/components.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/admin.css">
</head>
<body>
  <div class="auth-page">
    <div class="auth-card card">
      <img src="<?= htmlspecialchars($assetBase) ?>/img/logo.png" alt="Sneeze" class="brand-logo brand-logo--full" width="200" height="56">
      <h1><?= htmlspecialchars($title) ?></h1>
      <div id="reset-status" class="contact-form__status hidden" role="alert"></div>

      <form id="request-form">
        <p class="contact-modal__lead">Forgot your password? Enter your username or the email address on your account and we will send you a link, if there is one.</p>
        <div class="contact-form__field">
          <label for="identifier">Username or email</label>
          <input type="text" id="identifier" name="identifier" autocomplete="username" required>
        </div>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Send reset link</button>
        </div>
      </form>

      <form id="new-form" class="hidden">
        <p class="contact-modal__lead">Choose a new password for <strong id="reset-username"></strong>.</p>
        <div class="contact-form__field">
          <label for="reset-new">New password</label>
          <input type="password" id="reset-new" autocomplete="new-password" minlength="8" required>
        </div>
        <div class="contact-form__field">
          <label for="reset-confirm">Repeat new password</label>
          <input type="password" id="reset-confirm" autocomplete="new-password" minlength="8" required>
        </div>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Change password</button>
        </div>
      </form>

      <p class="muted" style="margin-top:1rem"><a id="back-to-login" href="<?= htmlspecialchars(Config::routeUrl('login')) ?>">Back to sign in</a></p>
    </div>
  </div>
  <script type="module" src="<?= htmlspecialchars($assetBase) ?>/js/reset.js"></script>
</body>
</html>
