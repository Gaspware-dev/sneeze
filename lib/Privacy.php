<?php

declare(strict_types=1);

/**
 * GDPR helpers: find, export and erase the personal data Sneeze stores about one person, looked up by an
 * email address or username. Covers form submissions (any field that equals the lookup value) and user
 * accounts. The audit log keeps its security records. Plugin-held data is not touched here.
 */
final class Privacy
{
    /** @return array{subject: string, exported_at: string, form_submissions: list<array<string, mixed>>, users: list<array<string, mixed>>} */
    public static function export(string $subject): array
    {
        $subject = trim($subject);
        $users = [];
        foreach (self::matchingUsers($subject) as $u) {
            $profile = UserProfiles::get((int) $u['id']) ?? [];
            $users[] = [
                'id' => (int) $u['id'],
                'username' => (string) $u['username'],
                'email' => (string) $u['email'],
                'role' => (string) $u['role'],
                'created_at' => (string) $u['created_at'],
                'display_name' => $profile['display_name'] ?? '',
                'bio' => $profile['bio'] ?? '',
                'links' => $profile['links'] ?? [],
            ];
        }
        return [
            'subject' => $subject,
            'exported_at' => gmdate('c'),
            'form_submissions' => $subject === '' ? [] : Forms::findBySubject($subject),
            'users' => $users,
        ];
    }

    /**
     * Deletes matching form submissions and user accounts. The signed-in admin and the last admin are kept
     * and listed in "kept" so the caller can say why.
     *
     * @return array{form_submissions: int, users: int, kept: list<string>}
     */
    public static function erase(string $subject, int $actingUserId): array
    {
        $subject = trim($subject);
        $kept = [];
        $deleted = 0;
        $pdo = Database::pdo();
        foreach (self::matchingUsers($subject) as $u) {
            $admins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
            if ((int) $u['id'] === $actingUserId) {
                $kept[] = $u['username'] . ' (you cannot erase your own account)';
            } elseif ($u['role'] === 'admin' && $admins <= 1) {
                $kept[] = $u['username'] . ' (last admin)';
            } else {
                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $u['id']]);
                $deleted++;
            }
        }
        $forms = 0;
        foreach (Forms::findBySubject($subject) as $row) {
            Forms::delete((int) $row['id']);
            $forms++;
        }
        return ['form_submissions' => $forms, 'users' => $deleted, 'kept' => $kept];
    }

    /** @return list<array<string, mixed>> */
    private static function matchingUsers(string $subject): array
    {
        if ($subject === '') {
            return [];
        }
        $stmt = Database::pdo()->prepare('SELECT id, username, email, role, created_at FROM users WHERE lower(username) = lower(?) OR (email != \'\' AND lower(email) = lower(?))');
        $stmt->execute([$subject, $subject]);
        return $stmt->fetchAll() ?: [];
    }
}
