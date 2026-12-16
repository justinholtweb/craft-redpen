<?php

namespace justinholtweb\redpen\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\web\Controller;
use justinholtweb\redpen\Plugin;
use justinholtweb\redpen\text\Fragment;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The endpoints the review panel talks to.
 */
class ReviewController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requirePermission(Plugin::PERMISSION_REVIEW);

        return parent::beforeAction($action);
    }

    /**
     * Reviews an element and returns its issues.
     *
     * Accepts the form's current field values so the panel reflects what is on screen rather than what
     * is in the database — checking the saved version would report issues the editor has already fixed
     * but not yet saved.
     */
    public function actionCheck(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $element = $this->element((int)$request->getBodyParam('elementId'), $request->getBodyParam('siteId'));

        $plugin = Plugin::getInstance();
        $profile = $plugin->profiles->forElement($element);

        // Draft values posted from the form, keyed by field path.
        $draft = $request->getBodyParam('values');
        $fragments = is_array($draft) && $draft !== []
            ? $this->fragmentsFromDraft($draft, $element)
            : $plugin->extractors->forElement($element);

        $result = $plugin->review->reviewFragments($fragments, $profile, $element);

        return $this->asJson([
            'success' => true,
            'profile' => ['handle' => $profile->handle, 'name' => $profile->name],
        ] + $result->toArray());
    }

    /**
     * Dismisses one issue for this element.
     */
    public function actionDismiss(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $element = $this->element((int)$request->getBodyParam('elementId'), $request->getBodyParam('siteId'));

        $this->requireCanDismiss($element);

        $ruleId = (string)$request->getRequiredBodyParam('ruleId');
        $textHash = (string)$request->getRequiredBodyParam('textHash');

        if (!Plugin::getInstance()->review->dismiss($element, $ruleId, $textHash, $request->getBodyParam('note'))) {
            return $this->asFailure(Craft::t('redpen', 'Couldn’t dismiss that issue.'));
        }

        return $this->asSuccess(Craft::t('redpen', 'Issue dismissed.'));
    }

    /**
     * Restores a dismissed issue.
     */
    public function actionUndismiss(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $element = $this->element((int)$request->getBodyParam('elementId'), $request->getBodyParam('siteId'));

        $this->requireCanDismiss($element);

        $textHash = (string)$request->getRequiredBodyParam('textHash');

        Plugin::getInstance()->review->undismiss($element, $textHash);

        return $this->asSuccess(Craft::t('redpen', 'Issue restored.'));
    }

    /**
     * Builds fragments from values posted by the edit form.
     *
     * The panel sends `{path: {value, format, label, fieldHandle, prose}}`, which mirrors what the
     * extractors would have produced from saved content. Anything malformed is skipped rather than
     * guessed at.
     *
     * @param array<string, mixed> $draft
     * @return Fragment[]
     */
    private function fragmentsFromDraft(array $draft, ElementInterface $element): array
    {
        $fragments = [];

        foreach ($draft as $path => $data) {
            if (!is_array($data)) {
                continue;
            }

            $value = $data['value'] ?? null;

            if (!is_string($value) || trim(strip_tags($value)) === '') {
                continue;
            }

            $format = ($data['format'] ?? '') === Fragment::FORMAT_HTML
                ? Fragment::FORMAT_HTML
                : Fragment::FORMAT_PLAIN;

            $fragments[] = new Fragment(
                source: $value,
                format: $format,
                fieldHandle: (string)($data['fieldHandle'] ?? $path),
                label: (string)($data['label'] ?? $path),
                blockPath: (string)$path,
                elementId: $element->id,
                siteId: $element->siteId,
                language: $element->getSite()->language,
                prose: (bool)($data['prose'] ?? true),
            );
        }

        return $fragments;
    }

    /**
     * Dismissals are stored against the canonical element (see Review::dismissalElementId()), so
     * changing one changes what everyone sees on the entry itself. Being able to save your own draft is
     * not enough; you must be able to save the canonical element too.
     */
    private function requireCanDismiss(ElementInterface $element): void
    {
        $user = Craft::$app->getUser()->getIdentity();
        $elements = Craft::$app->getElements();

        if (!$elements->canSave($element, $user)) {
            throw new ForbiddenHttpException('You aren’t allowed to change this element.');
        }

        if ($element->getIsDerivative() && !$elements->canSave($element->getCanonical(), $user)) {
            throw new ForbiddenHttpException('You aren’t allowed to change this element.');
        }
    }

    private function element(int $elementId, mixed $siteId): ElementInterface
    {
        if ($elementId === 0) {
            throw new BadRequestHttpException('No element id given.');
        }

        $element = Craft::$app->getElements()->getElementById(
            $elementId,
            null,
            $siteId !== null ? (int)$siteId : null,
        );

        if ($element === null) {
            throw new NotFoundHttpException('Element not found.');
        }

        // Reviewing content reveals it, so the reader must be allowed to see it in the first place.
        if (!Craft::$app->getElements()->canView($element, Craft::$app->getUser()->getIdentity())) {
            throw new ForbiddenHttpException('You aren’t allowed to view this element.');
        }

        return $element;
    }
}
