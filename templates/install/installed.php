<div class="container">
    <h2>Installation Complete</h2>
    <p class="success">Installation completed successfully.</p>
    <?php if (!$verificationSent): ?>
        <p class="error">The verification email could not be sent. Fix the mail configuration, then
            <a href="<?= e(url('/resend-verification')) ?>">request a new verification link</a>.</p>
    <?php endif; ?>
    <p><strong>Post-Installation Steps:</strong></p>
    <ol style="text-align: left;">
        <li><strong>Verify your email</strong> by opening the verification link and confirming your address.</li>
        <li><strong>Delete install.php</strong> from the public/ directory (optional — it locks itself, but removing it is best practice).</li>
        <li><strong>Set up a cron job</strong> to run the reminder sender every minute:<br>
            <code>* * * * * php <?= e($cronPath) ?></code></li>
    </ol>
    <a href="<?= e(url('/login')) ?>" class="btn">Go to Login</a>
</div>
