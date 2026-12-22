<?php

namespace ColissimoLabel\Controller\Admin;

use ColissimoLabel\ColissimoLabel;
use ColissimoLabel\Model\ColissimoLabel as ColissimoLabelModel;
use ColissimoLabel\Model\ColissimoLabelQuery;
use ColissimoLabel\Request\Helper\BordereauRequestAPIConfiguration;
use ColissimoLabel\Service\SOAPService;
use DateTime;
use Exception;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Annotation\Route;
use Thelia\Controller\Admin\AdminController;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Tools\TokenProvider;
use Thelia\Tools\URL;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

#[Route('/admin/module/ColissimoLabel', name: 'colissimo_label_')]
class BordereauController extends AdminController
{
    private const FLASH_ERROR = 'colissimo_label_bordereau_error';

    private const BORDEREAUX_PER_PAGE = 20;

    public function __construct(private readonly Environment $twig)
    {
    }

    /**
     * Render the bordereau list page, with the error left by a previous action if any.
     */
    #[Route('/bordereaux', name: 'bordereau_list', methods: 'GET')]
    public function listBordereauAction(Request $request): Response
    {
        if (null !== $response = $this->checkAuth(AdminResources::ORDER, [], AccessManager::VIEW)) {
            return $response;
        }

        $errors = $request->getSession()->getFlashBag()->get(self::FLASH_ERROR);

        // Read from the raw bag: an array in the address must not end in an error.
        return $this->renderBordereauList($errors[0] ?? null, $request->query->all()['page'] ?? '1');
    }

    private function renderBordereauList(?string $error, mixed $requestedPage): Response
    {
        /* We make sure the folders exist, and create them otherwise */
        ColissimoLabel::checkLabelFolder();
        $lastBordereauDate = ColissimoLabel::getConfigValue(ColissimoLabel::CONFIG_KEY_LAST_BORDEREAU_DATE);

        /** We get every bordereau file from the bordereau folder */
        $finder = new Finder();
        $finder->files()->in(ColissimoLabel::BORDEREAU_FOLDER);

        /** We set a variable for the name and path of every found bordereau file, to be used in the template */
        $bordereaux = [];
        foreach ($finder as $file) {
            $bordereaux[] = [
                'name' => $file->getRelativePathname(),
                'path' => $file->getRealPath(),
            ];
        }

        /* We sort the bordereau by last created date */
        sort($bordereaux);
        $bordereaux = array_reverse($bordereaux);

        // A page that does not exist, or is not a number, shows the last one.
        $lastPage = max(1, (int) ceil(\count($bordereaux) / self::BORDEREAUX_PER_PAGE));
        $currentPage = \is_string($requestedPage) && ctype_digit($requestedPage) ? (int) $requestedPage : 0;
        if ($currentPage < 1 || $currentPage > $lastPage) {
            $currentPage = $lastPage;
        }
        $bordereaux = \array_slice($bordereaux, ($currentPage - 1) * self::BORDEREAUX_PER_PAGE, self::BORDEREAUX_PER_PAGE);

        /* We render the page */
        return new Response($this->twig->render(
            '@ColissimoLabelModule/backOffice/default-twig/colissimo-label/bordereau-list.html.twig',
            compact('lastBordereauDate', 'bordereaux', 'error', 'currentPage', 'lastPage')
        ));
    }

    /**
     * Render the label list page.
     *
     * @return Response
     */
    #[Route('/labels', name: 'labels')]
    public function listLabelsAction(
        Request $request,
        \Thelia\Core\Form\TheliaFormFactory $formFactory,
        \ColissimoLabel\Service\OrdersNotSentProvider $ordersProvider
    ): Response {
        if (null !== $response = $this->checkAuth(AdminResources::ORDER, [], AccessManager::VIEW)) {
            return $response;
        }

        ColissimoLabel::checkLabelFolder();

        $form = $formFactory->createForm(\ColissimoLabel\Form\LabelGenerationForm::getName());

        return new Response($this->twig->render(
            '@ColissimoLabelModule/backOffice/default-twig/colissimo-label/labels.html.twig',
            [
                'form' => $form->createView()->getView(),
                'rows' => $ordersProvider->getRows($request->getLocale()),
            ]
        ));
    }

    /**
     * Generate the bordereau, using the tracking/parcel numbers from the labels and the date since the
     * last time it was done.
     *
     * @return Response
     *
     * @throws Exception
     */
    #[Route('/bordereau/generate', name: 'bordereau_generate', methods: 'POST')]
    public function generateBordereauAction(Request $request, TokenProvider $tokenProvider): Response
    {
        if (null !== $response = $this->checkAuth(AdminResources::ORDER, [], AccessManager::UPDATE)) {
            return $response;
        }

        $tokenProvider->checkToken((string) $request->request->get('_token'));

        /* Checking that the folder exists, and creates it otherwise */
        ColissimoLabel::checkLabelFolder();

        $lastBordereauDate = ColissimoLabel::getConfigValue(ColissimoLabel::CONFIG_KEY_LAST_BORDEREAU_DATE);

        /** We get the information of all labels since the last time we created a bordereau with this method */
        $labels = ColissimoLabelQuery::create()
            ->filterByCreatedAt($lastBordereauDate, Criteria::GREATER_THAN)
            ->find();

        $parcelNumbers = [];

        /** @var ColissimoLabelModel $label */
        foreach ($labels as $label) {
            $parcelNumbers[] = $label->getTrackingNumber();
        }

        $service = new SOAPService();
        $APIConfiguration = new BordereauRequestAPIConfiguration();
        $APIConfiguration->setContractNumber(ColissimoLabel::getConfigValue(ColissimoLabel::CONFIG_KEY_CONTRACT_NUMBER));
        $APIConfiguration->setPassword(ColissimoLabel::getConfigValue(ColissimoLabel::CONFIG_KEY_PASSWORD));

        try {
            $parseResponse = $service->callGenerateBordereauByParcelsNumbersAPI($APIConfiguration, $parcelNumbers);
        } catch (\SoapFault $soapFault) {
            return $this->redirectToBordereauList($request, 'Error : '.$soapFault->getMessage());
        }

        $resultAttachment = $parseResponse->attachments;

        if (!isset($resultAttachment[0])) {
            if (!isset($parseResponse->soapResponse['data'])) {
                return $this->redirectToBordereauList($request, 'No label found');
            }

            return $this->redirectToBordereauList($request, 'Error : '.$this->getError($parseResponse->soapResponse['data']));
        }
        $bordereauContent = $resultAttachment[0];
        $fileContent = $bordereauContent['data'];

        if ('' == $fileContent) {
            throw new Exception('File is empty');
        }

        /** We save the file on the server */
        $filePath = ColissimoLabel::getBordereauPath('bordereau_'.(new DateTime())->format('Y-m-d_H-i-s'));
        $fileSystem = new Filesystem();
        $fileSystem->dumpFile(
            $filePath,
            $fileContent
        );

        /* We set the new date for the next time we want to use this method */
        ColissimoLabel::setConfigValue(ColissimoLabel::CONFIG_KEY_LAST_BORDEREAU_DATE, (new DateTime())->format('Y-m-d H:i:s'));

        /* We reload the list of bordereau */
        return $this->redirectToBordereauList($request);
    }

    /**
     * Answer a form posted from the list with a redirect, so that a reload does not post it again.
     */
    private function redirectToBordereauList(Request $request, ?string $error = null): Response
    {
        if (null !== $error) {
            $request->getSession()->getFlashBag()->add(self::FLASH_ERROR, $error);
        }

        return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/module/ColissimoLabel/bordereaux'));
    }

    /**
     * Return the error message contained in the SOAP response from Colissimo.
     *
     * @param $data
     *
     * @return string
     */
    protected function getError($data): string
    {
        $errorMessage = explode('<messageContent>', (string) $data);
        if (!isset($errorMessage[1])) {
            return 'Unknown error';
        }

        return explode('</messageContent>', $errorMessage[1])[0];
    }

    /**
     * Retrieve a bordereau on the server given its filename passed in the request, and return it as a binary response.
     */
    #[Route('/bordereau/download', name: 'bordereau_download', methods: 'GET')]
    public function downloadBordereauAction(Request $request): Response
    {
        if (null !== $response = $this->checkAuth(AdminResources::ORDER, [], AccessManager::VIEW)) {
            return $response;
        }

        $fileName = (string) $request->query->get('fileName');

        if (null === $filePath = $this->resolveBordereauPath($fileName)) {
            return $this->redirectToBordereauList($request, 'Bordereau not found');
        }

        $response = new BinaryFileResponse($filePath);

        /* Download instead of opening the label in a window, if requested */
        if ($request->query->get('stay')) {
            $response->setContentDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                basename($filePath)
            );
        }

        return $response;
    }

    /**
     * Deletes a bordereau file, then reload the page.
     */
    #[Route('/bordereau/delete', name: 'delete', methods: 'POST')]
    public function deleteBordereauAction(Request $request, TokenProvider $tokenProvider): Response
    {
        if (null !== $response = $this->checkAuth(AdminResources::ORDER, [], AccessManager::UPDATE)) {
            return $response;
        }

        $tokenProvider->checkToken((string) $request->request->get('_token'));

        $fileName = (string) $request->request->get('fileName');

        if (null !== $filePath = $this->resolveBordereauPath($fileName)) {
            (new Filesystem())->remove($filePath);
        }

        return $this->redirectToBordereauList($request);
    }

    /**
     * Resolve a bordereau file name to an absolute path confined to BORDEREAU_FOLDER.
     * Returns null if the file escapes the folder or does not exist (defeats path traversal).
     */
    private function resolveBordereauPath(string $fileName): ?string
    {
        $baseDir = realpath(ColissimoLabel::BORDEREAU_FOLDER);

        if (false === $baseDir || '' === $fileName) {
            return null;
        }

        $candidate = realpath($baseDir.DIRECTORY_SEPARATOR.basename($fileName));

        if (false === $candidate || !is_file($candidate) || !str_starts_with($candidate, $baseDir.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $candidate;
    }
}
