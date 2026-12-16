<?php
/**
 * @var string[] $errors
 * @var bool     $success
 * @var bool     $isTokenValid
 * @var string   $email
 * @var string   $token
 * @var string   $login
 */
use App\Core\Csrf;
?>
<div class="card account-card">
    <h1>Activation du compte</h1>

    <?php if ($success): ?>
        <div class="alert alert-success">Votre compte est activé. Vous pouvez maintenant vous connecter.</div>
        <p><a href="/login" class="btn btn-primary">Se connecter</a></p>
    <?php elseif ($isTokenValid): ?>
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= htmlspecialchars($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <p>Choisissez votre pseudo et votre mot de passe pour activer le compte <strong><?= htmlspecialchars($email) ?></strong>.</p>

        <form method="post" action="/activate">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(Csrf::token()) ?>">
            <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
            <p>
                <label for="login">Pseudo</label>
                <input type="text" id="login" name="login" value="<?= htmlspecialchars($login) ?>" minlength="3" maxlength="30" pattern="[A-Za-z0-9_\-]{3,30}" required>
            </p>
            <p>
                <label for="password">Mot de passe (8 caractères minimum)</label>
                <input type="password" id="password" name="password" minlength="8" required>
            </p>
            <p>
                <label for="confirmation">Confirmer le mot de passe</label>
                <input type="password" id="confirmation" name="confirmation" minlength="8" required>
            </p>
            <button type="submit" class="btn btn-primary">Activer mon compte</button>
        </form>
    <?php else: ?>
        <div class="alert alert-danger">Lien d'activation invalide ou expiré.</div>
        <p><a href="/login" class="btn btn-secondary">Retour à la connexion</a></p>
    <?php endif; ?>
</div>