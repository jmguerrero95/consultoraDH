<?php

declare(strict_types=1);

namespace App\Domain\Audit;

/**
 * Catalogue of auditable actions in A01.
 *
 * Names are dotted and grouped by domain so that they stay predictable when the
 * business modules are added (`payments.register`, `periods.close`, ...).
 */
enum AuditAction: string
{
    // Authentication
    case LoginSucceeded = 'auth.login.succeeded';
    case LoginFailed = 'auth.login.failed';
    case LoginRejectedInactive = 'auth.login.rejected_inactive';
    case SessionRejectedInactive = 'auth.session.rejected_inactive';
    case Logout = 'auth.logout';
    case SessionChecked = 'auth.session.checked';

    // Password recovery
    case PasswordResetRequested = 'auth.password.reset_requested';
    case PasswordResetCompleted = 'auth.password.reset_completed';

    // Profile
    case ProfileUpdated = 'profile.updated';
    case EmailAddressChanged = 'profile.email_changed';
    case PasswordChanged = 'profile.password_changed';

    // Administration
    case AdministratorCreated = 'admin.created';

    // --- A02: clients -------------------------------------------------
    case ClientCreated = 'client.created';
    case ClientUpdated = 'client.updated';
    case ClientActivated = 'client.activated';
    case ClientDeactivated = 'client.deactivated';

    // --- A02: companies -----------------------------------------------
    case CompanyCreated = 'company.created';
    case CompanyUpdated = 'company.updated';
    case CompanyActivated = 'company.activated';
    case CompanyDeactivated = 'company.deactivated';

    // --- A02: client/company relationships -----------------------------
    case RelationshipCreated = 'relationship.created';
    case RelationshipClosed = 'relationship.closed';
    case RelationshipTransferred = 'relationship.transferred';
    case RelationshipParallelAuthorized = 'relationship.parallel_authorized';

    // --- A02: affiliations --------------------------------------------
    case AffiliationCreated = 'affiliation.created';
    case AffiliationClosed = 'affiliation.closed';
    case AffiliationChanged = 'affiliation.changed';

    // --- A02: social security entity catalogue ------------------------
    case SocialSecurityEntityCreated = 'social_security_entity.created';
    case SocialSecurityEntityUpdated = 'social_security_entity.updated';
    case SocialSecurityEntityDeactivated = 'social_security_entity.deactivated';

    // --- A03: monthly periods ------------------------------------------
    case PeriodCreated = 'period.created';
    case PeriodClosed = 'period.closed';
    case PeriodReopened = 'period.reopened';

    // --- A03: cutoff configuration -------------------------------------
    case CutoffRuleCreated = 'cutoff_rule.created';
    case CutoffRuleUpdated = 'cutoff_rule.updated';

    // --- A03: monthly rates --------------------------------------------
    case RateCreated = 'rate.created';
    case RateUpdated = 'rate.updated';

    // --- A03: obligations and adjustments ------------------------------
    case ObligationGenerated = 'obligation.generated';
    case ObligationAdjusted = 'obligation.adjusted';
    case ObligationAdjustmentReversed = 'obligation.adjustment_reversed';

    // --- A03: payments and allocations ---------------------------------
    case PaymentCreated = 'payment.created';
    case PaymentAllocated = 'payment.allocated';
    case PaymentAllocationReversed = 'payment.allocation_reversed';
    case PaymentAutoAllocated = 'payment.auto_allocated';
    case PaymentVoided = 'payment.voided';

    // --- A04: imports --------------------------------------------------------
    //
    // §13: "Emitir eventos de auditoría por cambios de dominio importantes" and "La acción
    // batch `import.applied` debe incluir conteos agregados."
    //
    // The four A02/A03 domain actions an import performs already emit their own events —
    // `RelationshipCreated`, `AffiliationCreated`, `RateCreated` — through the same domain
    // services an operator's manual change goes through. What the batch needs on top is one
    // event that says *this batch* wrote them, with the counts and the plan revision, so
    // "which import put this relationship here" is answerable from the trail alone rather than
    // by guessing from timestamps.
    //
    // Before this, an import wrote nothing of its own: the audit trail recorded thousands of
    // domain events with no link to the batch that caused them, and no record that an import
    // had been applied at all.

    case ImportUploaded = 'import.uploaded';
    case ImportParsed = 'import.parsed';
    case IssueResolved = 'import.issue_resolved';
    case PlanBuilt = 'import.plan_built';
    case ImportApplied = 'import.applied';
    case ImportCancelled = 'import.cancelled';
    case ImportFailed = 'import.failed';

    // --- A05: contribution sheets ("planillas") --------------------------------
    //
    // §9.8: every meaningful business mutation names who, when, and what changed. A planilla is the
    // clearest case for it — it is the record of a monthly operational decision, so the trail has to
    // say who validated, who submitted, who paid and who cancelled, not merely that the status
    // changed.
    case ContributionSheetCreated = 'planilla.created';
    case ContributionSheetValidated = 'planilla.validated';
    case ContributionSheetReturnedToDraft = 'planilla.returned_to_draft';
    case ContributionSheetSubmitted = 'planilla.submitted';
    case ContributionSheetPaid = 'planilla.paid';
    case ContributionSheetCancelled = 'planilla.cancelled';
    case ContributionSheetUpdated = 'planilla.updated';
    case ContributionSheetFileUploaded = 'planilla.file_uploaded';

    // --- A05: novelties and tasks -----------------------------------------------
    case NoveltyCreated = 'novelty.created';
    case NoveltyResolved = 'novelty.resolved';
    case NoveltyCancelled = 'novelty.cancelled';
    case TaskCreated = 'task.created';
    case TaskReassigned = 'task.reassigned';
    case TaskCompleted = 'task.completed';
    case TaskCancelled = 'task.cancelled';

    // --- A05: documents --------------------------------------------------------
    case DocumentTypeCreated = 'document_type.created';
    case DocumentUploaded = 'document.uploaded';
    case DocumentReviewed = 'document.reviewed';
    case DocumentApproved = 'document.approved';
    case DocumentRejected = 'document.rejected';
    case DocumentArchived = 'document.archived';
    case DocumentDelivered = 'document.delivered';
    case DocumentRequestCreated = 'document_request.created';
    case DocumentRequestReceived = 'document_request.received';
    case DocumentRequestReviewed = 'document_request.reviewed';
    case DocumentRequestApproved = 'document_request.approved';
    case DocumentRequestRejected = 'document_request.rejected';
    case DocumentRequestCancelled = 'document_request.cancelled';

    // --- A05: portal -----------------------------------------------------------
    case PortalAccountCreated = 'portal_account.created';
    case PortalAccountActivated = 'portal_account.activated';
    case PortalAccountDeactivated = 'portal_account.deactivated';
    case ClientProfileUpdateRequested = 'client_profile_update.requested';
    case ClientProfileUpdateApplied = 'client_profile_update.applied';
    case ClientProfileUpdateRejected = 'client_profile_update.rejected';

    // --- A05: reporting ----------------------------------------------------------
    case GeneratedReportRequested = 'report.requested';
    case GeneratedReportDownloaded = 'report.downloaded';
    case ReportScheduleCreated = 'report_schedule.created';
    case ReportScheduleUpdated = 'report_schedule.updated';
    case ReportScheduleDeactivated = 'report_schedule.deactivated';
    case ReportScheduleRan = 'report_schedule.ran';

    // --- A06: soporte -----------------------------------------------------------
    case SupportConversationCreated = 'support.conversation.created';
    case SupportConversationAssigned = 'support.conversation.assigned';
    case SupportConversationQueueChanged = 'support.conversation.queue_changed';
    case SupportConversationUpdated = 'support.conversation.updated';
    case SupportConversationResolved = 'support.conversation.resolved';
    case SupportConversationClosed = 'support.conversation.closed';
    case SupportConversationReopened = 'support.conversation.reopened';
    case SupportMessageClientReceived = 'support.message.client_received';
    case SupportMessageStaffSent = 'support.message.staff_sent';
    case SupportNoteCreated = 'support.note.created';
    case SupportMessageCreated = 'support.message.created';
    case SupportReadStateUpdated = 'support.read.updated';
    case SupportDeliveryRecorded = 'support.delivery.created';
    case SupportSlaWarning = 'support.sla.warning';
    case SupportSlaBreached = 'support.sla.breached';
    case SupportSlaRecovered = 'support.sla.recovered';

    /*
     * NOTIF-03: administration of the notification channels.
     *
     * Credential changes are recorded by key and source, never by value; the
     * audit trail is read by people and exported to files, and a bot token in
     * it would be a second copy of the secret.
     */
    case TelegramEndpointCreated = 'telegram.endpoint.created';
    case TelegramEndpointUpdated = 'telegram.endpoint.updated';
    case TelegramEndpointRevoked = 'telegram.endpoint.revoked';
    case TelegramBindingReleased = 'telegram.binding.released';
    case TelegramCredentialsUpdated = 'telegram.credentials.updated';
    case TelegramWebhookRegistered = 'telegram.webhook.registered';
    case TelegramWebhookSecretRotated = 'telegram.webhook.secret_rotated';
    case TelegramWebhookDisabled = 'telegram.webhook.disabled';
    case TelegramReconciliationResolved = 'telegram.reconciliation.resolved';
    case PushSettingsUpdated = 'push.settings.updated';
    case PushSubscriptionRevoked = 'push.subscription.revoked';
    case PushTestSent = 'push.test.sent';
    case NotificationPreferencesUpdated = 'notification.preferences.updated';

    /*
     * A07: the cloud assistant.
     *
     * What is recorded is the shape of the request and its outcome: which tool,
     * whether it was allowed, which provider and model answered. Never the
     * credential — a provider key is a secret and an audit row is read by people
     * and exported to files.
     */
    case AiQuestionAsked = 'ai.question.asked';
    case AiAnswered = 'ai.answered';
    case AiProposalCreated = 'ai.proposal.created';
    case AiProposalConfirmed = 'ai.proposal.confirmed';
    case AiProposalRejected = 'ai.proposal.rejected';
    case AiProposalFailed = 'ai.proposal.failed';

    // --- Samuel Empresarial integration ---------------------------------------
    case SamuelCredentialsUpdated = 'samuel.credentials.updated';
    case SamuelConnectionTested = 'samuel.connection.tested';
    case SamuelCatalogsSynced = 'samuel.catalogs.synced';
    case SamuelClientImported = 'samuel.client.imported';
    case SamuelPilaProfileUpdated = 'samuel.pila_profile.updated';
    case SamuelMappingUpdated = 'samuel.mapping.updated';
    case SamuelAlignmentExecuted = 'samuel.alignment.executed';
    case SamuelAffiliationSubmitted = 'samuel.affiliation.submitted';
    case SamuelDocumentsUploaded = 'samuel.documents.uploaded';
    case SamuelArlRequested = 'samuel.arl.requested';
    case SamuelAffiliateDeactivated = 'samuel.affiliate.deactivated';
    case SamuelPaymentSubmitted = 'samuel.payment.submitted';
    case SamuelPaymentConfirmed = 'samuel.payment.confirmed';
    case SamuelPaymentVoided = 'samuel.payment.voided';
    case SamuelPlanillaGenerated = 'samuel.planilla.generated';
    case SamuelPlanillaReported = 'samuel.planilla.reported';
    case SamuelPlanillaDeleted = 'samuel.planilla.deleted';
    case SamuelIncapacitySubmitted = 'samuel.incapacity.submitted';

    /**
     * Whether the action is a *mandatory* audit event.
     *
     * ## What this decides
     *
     * A critical action is one whose business effect cannot exist without its
     * trail entry: money in, money applied, money taken back, a debt adjusted,
     * a period closed, a rate changed, an affiliation or a relation changed, a
     * historical batch applied, an administrator created with a role.
     *
     * For those, the audit write and the business write are **one transactional
     * unit**. If the trail entry cannot be written, the mutation is rolled back
     * with it: a payment that exists without a `payment.created` row is money
     * nobody can explain, and a trail that can be missing an entry is not a
     * trail.
     *
     * Everything else is an *auxiliary* event: informative, worth recording, but
     * not worth failing a request over. A missing `support.note.created` row
     * must not roll back the note.
     *
     * The classification is declared here, next to the catalogue, so that
     * adding an action means deciding its class at the same time.
     */
    public function isCritical(): bool
    {
        return match ($this) {
            // A03 — money. Registering, applying, reversing and voiding a payment
            // are the four movements of the ledger.
            self::PaymentCreated,
            self::PaymentAllocated,
            self::PaymentAutoAllocated,
            self::PaymentAllocationReversed,
            self::PaymentVoided => true,

            // A03 — what is owed, and the period that owns it.
            self::ObligationGenerated,
            self::ObligationAdjusted,
            self::ObligationAdjustmentReversed,
            self::PeriodCreated,
            self::PeriodClosed,
            self::PeriodReopened => true,

            // A03 — the rules that decide how much is charged.
            self::RateCreated,
            self::RateUpdated,
            self::CutoffRuleCreated,
            self::CutoffRuleUpdated => true,

            // A02 — who is covered by whom, and by which company. These decide
            // which obligations exist at all.
            self::RelationshipCreated,
            self::RelationshipClosed,
            self::RelationshipTransferred,
            self::RelationshipParallelAuthorized,
            self::AffiliationCreated,
            self::AffiliationClosed,
            self::AffiliationChanged => true,

            // A04 — a historical batch applied is a bulk financial write.
            self::ImportApplied => true,

            // A05 — a generated report is a private artifact full of personal
            // data and money. It is published for download only if the request
            // that produced it is in the trail, so the audit entry and the
            // artifact are one unit: a failure to record it removes the file
            // and the row instead of leaving an untraceable download.
            self::GeneratedReportRequested => true,

            // A01 — an administrator is a role and a set of permissions.
            self::AdministratorCreated => true,

            default => false,
        };
    }
}
