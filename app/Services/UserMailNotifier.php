<?php

namespace App\Services;

use App\Mail\UserNotificationMail;
use App\Models\Article;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Prévient les utilisateurs par mail des décisions de l'administration.
 *
 * L'envoi a lieu après la réponse HTTP : l'admin n'attend pas le SMTP,
 * et une panne de mail n'empêche jamais la décision d'être enregistrée.
 * Les actions en lot envoient un seul mail par vendeur (pas de file
 * d'attente en production : 50 envois SMTP à la suite dépasseraient
 * les limites de temps et de quota d'envoi).
 */
class UserMailNotifier
{
    public const ARTICLE_ACTIONS = ['approved', 'blocked', 'to_modify'];

    public static function articleModerated(Article $article, string $action, ?string $reason = null): void
    {
        $seller = $article->user;
        if (! $seller || ! in_array($action, self::ARTICLE_ACTIONS, true)) {
            return;
        }

        $titre = '« ' . $article->titre . ' »';

        $mail = match ($action) {
            'approved' => new UserNotificationMail(
                subjectLine: 'Votre annonce est en ligne sur Lome+',
                heading: 'Votre annonce a été approuvée 🎉',
                recipientName: $seller->name,
                bodyText: "Bonne nouvelle : votre annonce {$titre} a été validée par notre équipe. Elle est maintenant visible par tous les acheteurs.",
                actionUrl: static::articleUrl($article),
                actionLabel: 'Voir mon annonce',
            ),
            'blocked' => new UserNotificationMail(
                subjectLine: 'Votre annonce a été bloquée',
                heading: 'Votre annonce a été bloquée',
                recipientName: $seller->name,
                bodyText: "Votre annonce {$titre} a été bloquée par notre équipe de modération. Elle n'est plus visible sur le site.\n\nSi vous pensez qu'il s'agit d'une erreur, contactez-nous via la messagerie de votre compte.",
                reason: $reason,
                reasonLabel: 'Motif :',
                actionUrl: route('mes_annonces'),
                actionLabel: 'Voir mes annonces',
            ),
            'to_modify' => new UserNotificationMail(
                subjectLine: 'Votre annonce doit être corrigée',
                heading: 'Une correction est demandée sur votre annonce',
                recipientName: $seller->name,
                bodyText: "Votre annonce {$titre} nécessite quelques corrections avant d'être publiée. Modifiez-la depuis « Mes annonces » : elle repassera automatiquement en validation.",
                reason: $reason,
                reasonLabel: 'Consignes :',
                actionUrl: route('mes_annonces'),
                actionLabel: 'Modifier mon annonce',
            ),
        };

        static::send($seller, $mail);
    }

    /**
     * Action en lot : un seul mail par vendeur, listant ses annonces.
     *
     * @param  Collection<int, Article>  $articles
     */
    public static function articlesModerated(Collection $articles, string $action, ?string $reason = null): void
    {
        $articles->groupBy('user_id')->each(function (Collection $sellerArticles) use ($action, $reason) {
            if ($sellerArticles->count() === 1) {
                static::articleModerated($sellerArticles->first(), $action, $reason);

                return;
            }

            $seller = $sellerArticles->first()->user;
            if (! $seller) {
                return;
            }

            $count = $sellerArticles->count();
            $titles = $sellerArticles->pluck('titre')->all();

            $mail = $action === 'approved'
                ? new UserNotificationMail(
                    subjectLine: "{$count} de vos annonces sont en ligne sur Lome+",
                    heading: 'Vos annonces ont été approuvées 🎉',
                    recipientName: $seller->name,
                    bodyText: "Bonne nouvelle : {$count} de vos annonces ont été validées par notre équipe et sont maintenant visibles par tous les acheteurs :",
                    items: $titles,
                    actionUrl: route('mes_annonces'),
                    actionLabel: 'Voir mes annonces',
                )
                : new UserNotificationMail(
                    subjectLine: "{$count} de vos annonces ont été bloquées",
                    heading: 'Certaines de vos annonces ont été bloquées',
                    recipientName: $seller->name,
                    bodyText: "Les annonces suivantes ont été bloquées par notre équipe de modération et ne sont plus visibles sur le site :",
                    items: $titles,
                    reason: $reason,
                    reasonLabel: 'Motif :',
                    actionUrl: route('mes_annonces'),
                    actionLabel: 'Voir mes annonces',
                );

            static::send($seller, $mail);
        });
    }

    public static function accountBlocked(User $user, ?string $reason = null): void
    {
        $contact = config('mail.admin_notification_address');

        static::send($user, new UserNotificationMail(
            subjectLine: 'Votre compte Lome+ a été suspendu',
            heading: 'Votre compte a été suspendu',
            recipientName: $user->name,
            bodyText: "Votre compte Lome+ a été suspendu par notre équipe. Vous ne pouvez plus vous connecter et vos annonces ne sont plus visibles."
                . ($contact ? "\n\nSi vous pensez qu'il s'agit d'une erreur, écrivez-nous à {$contact}." : ''),
            reason: $reason,
            reasonLabel: 'Motif :',
        ));
    }

    public static function accountUnblocked(User $user): void
    {
        static::send($user, new UserNotificationMail(
            subjectLine: 'Votre compte Lome+ est réactivé',
            heading: 'Votre compte est de nouveau actif',
            recipientName: $user->name,
            bodyText: 'Votre compte Lome+ a été réactivé. Vous pouvez à nouveau vous connecter et publier vos annonces.',
            actionUrl: route('login'),
            actionLabel: 'Me connecter',
        ));
    }

    public static function shopCertified(User $user, CarbonInterface $from, CarbonInterface $until): void
    {
        static::send($user, new UserNotificationMail(
            subjectLine: 'Votre boutique est certifiée par Lome+ !',
            heading: 'Votre boutique est certifiée 🎉',
            recipientName: $user->name,
            bodyText: "Lome+ a le plaisir de vous offrir le badge « Boutique certifiée », valable du {$from->format('d/m/Y')} au {$until->format('d/m/Y')}.\n\nDurant cette période, les acheteurs verront que vous êtes un vendeur de confiance et votre boutique bénéficiera d'une visibilité renforcée.",
            actionUrl: route('mes_annonces'),
            actionLabel: 'Voir mes annonces',
        ));
    }

    private static function articleUrl(Article $article): string
    {
        try {
            return $article->url();
        } catch (\Throwable) {
            return route('mes_annonces');
        }
    }

    private static function send(User $user, UserNotificationMail $mail): void
    {
        if ($user->isAdmin() || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $to = $user->email;

        app()->terminating(function () use ($mail, $to) {
            try {
                Mail::to($to)->send($mail);
            } catch (\Throwable $e) {
                Log::warning('Mail utilisateur non envoyé : ' . $e->getMessage(), ['to' => $to, 'subject' => $mail->subjectLine]);
            }
        });
    }
}
