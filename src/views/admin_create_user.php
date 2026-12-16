<?php
/**
 * @var string[]           $errors
 * @var string             $success
 * @var string             $email
 * @var int                $selectedRole
 * @var string[]           $allowedDomains
 * @var \App\Models\User[] $pendingInvitations
 */
use App\Core\Csrf;
?>
<div class="card members-card">
    <h1>Créer un compte utilisateur</h1>
    <p><a href="/account" class="btn btn-secondary btn-sm">« Retour à mon compte</a></p>

    <?php if ($success !== ''): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>
    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <section class="account-section">
        <h2>Nouvelle invitation</h2>
        <p>Domaines email autorisés : <strong><?= htmlspecialchars(implode(', ', $allowedDomains)) ?></strong>.</p>
        <form method="post" action="/admin/users/new">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(Csrf::token()) ?>">
            <p>
                <label for="email">Adresse email universitaire</label>
                <input type="email" id="email" name="email" value="<?= htmlspecialchars($email) ?>" placeholder="prenom.nom@etu.univ-amu.fr" required>
            </p>
            <p>
                <label for="role">Rôle</label>
                <select id="role" name="role">
                    <option value="1" <?= $selectedRole === 1 ? 'selected' : '' ?>>Élève</option>
                    <option value="2" <?= $selectedRole === 2 ? 'selected' : '' ?>>Professeur</option>
                    <option value="3" <?= $selectedRole === 3 ? 'selected' : '' ?>>Admin</option>
                </select>
            </p>
            <button type="submit" class="btn btn-primary">Envoyer l'invitation</button>
        </form>
    </section>

    <section class="account-section">
        <h2>Invitations en attente (<?= count($pendingInvitations) ?>)</h2>
        <?php if ($pendingInvitations === []): ?>
            <p class="members-empty">Aucune invitation en attente.</p>
        <?php else: ?>
            <table class="members-table">
                <thead>
                    <tr>
                        <th scope="col">Email</th>
                        <th scope="col">Rôle</th>
                        <th scope="col">Expire le</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingInvitations as $invite): ?>
                        <?php
                        $roleLabel = match ($invite->role) {
                            3 => 'Admin',
                            2 => 'Professeur',
                            default => 'Élève',
                        };
                        $expiresLabel = '—';
                        if ($invite->activationExpiresAt !== null) {
                            $ts = strtotime($invite->activationExpiresAt);
                            $expiresLabel = $ts !== false ? date('d/m/Y H:i', $ts) : $invite->activationExpiresAt;
                        }
                        ?>
                        <tr>
                            <td><?= htmlspecialchars($invite->email) ?></td>
                            <td><?= htmlspecialchars($roleLabel) ?></td>
                            <td class="member-date"><?= htmlspecialchars($expiresLabel) ?></td>
                            <td>
                                <form method="post" action="/admin/users/resend" class="admin-role-form">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(Csrf::token()) ?>">
                                    <input type="hidden" name="user_id" value="<?= $invite->id ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">Renvoyer</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>