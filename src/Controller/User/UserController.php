<?php 
namespace App\Controller\User;

use App\Controller\Invitation\InvitationController;
use App\Form\User\UserType;
use App\Entity\User\User;
use App\Notification\MailSetup;
use App\Password\ForgottenPasswords;
use App\Repository\Invitation\InvitationRepository;
use App\Repository\User\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Entity\Organization\Organization;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use App\Entity\User\CreateUserCommand;
use App\Entity\User\UpdateUserCommand;
use Symfony\Component\Form\FormErrorIterator;
use Symfony\Component\Form\FormError;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

class UserController extends AbstractController
{
    private const USERNAME_TAKEN_MESSAGE = 'flash.user.usernameTaken';
    
    /**
     * Lists all Users.
     *
     * This controller responds to two different routes with the same URL:
     *   * 'admin_user_index' is the route with a name that follows the same
     *     structure as the rest of the controllers of this class. 
     */
    #[Route('/admin/user', methods: ['GET'], name: 'admin_user_index')]
    public function index(UserRepository $users, InvitationRepository $invitations, MailSetup $mailSetup): Response
    {
        return $this->render('admin/user/index.html.twig', [
            'users' => $users->findBy(['isActive' => true], ['username' => 'ASC']),
            // Accounts that never signed in by design, such as the one the migrations write as, are not people to restore.
            'deleted' => array_values(array_filter(
                $users->findBy(['isActive' => false], ['username' => 'ASC']),
                static fn (User $user): bool => $user->getUpdatedBy() !== null
            )),
            'invitations' => $invitations->waiting(null),
            'mailConfigured' => $mailSetup->isConfigured(),
            'invitationToken' => InvitationController::TOKEN,
        ]);
    }
    
    #[Route('/admin/user/new', methods: ['GET', 'POST'], name: 'admin_user_new')]
    public function new(Request $request, UserPasswordHasherInterface $passwordHasher, ManagerRegistry $doctrine, UserRepository $users)
    {
        // 1) build the form
        $createUserCommand = new CreateUserCommand();
        $form = $this->createForm(UserType::class, $createUserCommand);        
        
        // 2) handle the submit (will only happen on POST)
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($users->isUsernameTaken((string) $createUserCommand->username)) {
                $this->addFlash('danger', self::USERNAME_TAKEN_MESSAGE);
                return $this->render(
                    '/admin/user/new.html.twig',
                    array('form' => $form->createView())
                    );
            }
            
        	//Handle the file stuff
        	$profilePictureFile = $form['profilePicture']->getData();        	
        	if($profilePictureFile)
        	{
        		$originalFilename = pathinfo($profilePictureFile->getClientOriginalName(), PATHINFO_FILENAME);
        		// this is needed to safely include the file name as part of the URL
        		$safeFilename = transliterator_transliterate('Any-Latin; Latin-ASCII; [^A-Za-z0-9_] remove; Lower()', $originalFilename);
        		$newFilename = $safeFilename.'-'.uniqid().'.'.$profilePictureFile->guessExtension();
        		
        		// Move the file to the directory where brochures are stored
        		try {
                    $profilePictureFile->move(
                        $this->getParameter('user_pictures_directory'),
                        $newFilename
                    );
        		} catch (FileException $e) {
        			// ... handle exception if something happens during file upload
        		}        		
        		$createUserCommand->profilePictureFilename = $newFilename;
        	}
        	
        	try
        	{
        		$user = $this->getUser()->createUser($createUserCommand, $passwordHasher);
        	}            
        	catch (\Exception $e)
        	{
        		$this->addFlash('danger', "Model Exception: ".$e->getMessage());
        		return $this->render(
        				'/admin/user/new.html.twig',
        				array('form' => $form->createView())
        				);
        	}
        	
        	
        	
            // 4) save the User!
            $entityManager = $doctrine->getManager();
            $entityManager->persist($user);
            try {
                $entityManager->flush();
            } catch (UniqueConstraintViolationException $e) {
                $this->addFlash('danger', self::USERNAME_TAKEN_MESSAGE);
                return $this->redirectToRoute('admin_user_new');
            }
            
            // ... do any other work - like sending them an email, etc
            $this->addFlash('success', 'flash.user.created');
            
            return $this->redirectToRoute('admin_user_index');
        }
        
        return $this->render(
            '/admin/user/new.html.twig',
            array('form' => $form->createView())
            );
    }
    
    /**
     * Finds and displays the User entity.
     *
     */
    #[Route('/user/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}', methods: ['GET'], name: 'user_show')]
    #[Route('/admin/user/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}', methods: ['GET'], name: 'admin_user_show')]
    public function show(User $user, MailSetup $mailSetup, ForgottenPasswords $forgotten): Response
    {        
        $this->denyAccessUnlessGranted('show', $user, 'Invoices can only be shown to their authors.');
        
        return $this->render('admin/user/show.html.twig', [
            'user' => $user,
            'passwordLink' => null,
            'mailConfigured' => $mailSetup->isConfigured(),
            'formWorks' => $forgotten->canBeAnswered(),
        ]);
    }
    
    /**
     * Displays a form to edit an existing user entity.
     *
     */
    #[Route('/user/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/edit', methods: ['GET', 'POST'], name: 'user_edit')]
    #[Route('/admin/user/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/edit', methods: ['GET', 'POST'], name: 'admin_user_edit')]
    #[IsGranted('edit', subject: 'user', message: 'Users can only be edited by their authors.')]
    public function edit(Request $request, User $user, UserPasswordHasherInterface $passwordHasher, ManagerRegistry $doctrine, UserRepository $users): Response
    {
    	$c = new UpdateUserCommand();
    	$user->mapTo($c);
              
            
        $form = $this->createForm(UserType::class, $c);
        $form->handleRequest($request);
        
        if ($form->isSubmitted() && $form->isValid()) {
        	if ($c->username !== null && $c->username !== '' && $users->isUsernameTaken($c->username, $user)) {
        		$this->addFlash('danger', self::USERNAME_TAKEN_MESSAGE);
        		return $this->render('admin/user/edit.html.twig', [
        				'user' => $user,
        				'form' => $form->createView(),
        				'showChangePassword' => $this->getUser() === $user,
        		]);
        	}
        	
        	//Handle the file stuff
        	$profilePictureFile = $form['profilePicture']->getData();
        	$hadProfilePicture = $user->hasProfilePicture();
        	$oldProfilePictureFilename = $user->getProfilePictureFilename();
        	if($profilePictureFile)
        	{
        		$originalFilename = pathinfo($profilePictureFile->getClientOriginalName(), PATHINFO_FILENAME);
        		// this is needed to safely include the file name as part of the URL
        		$safeFilename = transliterator_transliterate('Any-Latin; Latin-ASCII; [^A-Za-z0-9_] remove; Lower()', $originalFilename);
        		$newFilename = $safeFilename.'-'.uniqid().'.'.$profilePictureFile->guessExtension();
        		$c->profilePictureFilename = $newFilename;
        	}
        	
        	try 
        	{
        		$user->update($c, $this->getUser(), $passwordHasher);
        	} 
        	catch (\Exception $e) 
        	{
        		$this->addFlash('danger', "Model Exception: ".$e->getMessage());
        		return $this->render('admin/user/edit.html.twig', [
        				'user' => $user,
        				'form' => $form->createView(),
        				'showChangePassword' => true,
        		]);
        	}
        	
        	if($profilePictureFile)
        	{
        		// Move the file to the directory where brochures are stored
        		try {
                    $profilePictureFile->move(
                        $this->getParameter('user_pictures_directory'),
                        $newFilename
                    );
        			
        			//delete old file
        			if($hadProfilePicture)
        				unlink($this->getParameter('user_pictures_directory').'/'.$oldProfilePictureFilename);
        		} catch (\Exception $e) {
        			$this->addFlash('warning', "File Exception: ".$e->getMessage());
        			return $this->render('admin/user/edit.html.twig', [
        					'user' => $user,
        					'form' => $form->createView(),
        					'showChangePassword' => true,
        			]);
        		}
        	}
            
                                   
            $doctrine->getManager()->persist($user);
            
            try {
                $doctrine->getManager()->flush();
            } catch (UniqueConstraintViolationException $e) {
                $this->addFlash('danger', self::USERNAME_TAKEN_MESSAGE);
                return $this->redirectToRoute($request->attributes->get('_route'), ['id' => $user->getId()]);
            }
            
            $this->addFlash('success', 'flash.user.updated');
            
            return $this->redirectToRoute('admin_user_show', ['id' => $user->getId()]);
        
        }
        
        if($form->isSubmitted() && !$form->isValid())
        {
        	foreach($form->getErrors(true) as $e)
        	{
        		$this->addFlash('danger', $e->getMessage());
        	}
        }
        
        return $this->render('admin/user/edit.html.twig', [
            'user' => $user,
            'form' => $form->createView(),
        	'showChangePassword' => $this->getUser() === $user,
        ]);
    }
    
    /**
     * Deletes a User entity.
     *
     */
    #[Route('/admin/user/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/delete', methods: ['POST'], name: 'admin_user_delete')]
    #[IsGranted('delete', subject: 'user')]
    public function delete(Request $request, User $user, ManagerRegistry $doctrine): Response
    {
        if (!$this->isCsrfTokenValid('delete', $request->request->get('token'))) {
            return $this->redirectToRoute('admin_user_index');
        }

        $current = $this->getUser();
        if (! $current instanceof User) {
            throw $this->createAccessDeniedException();
        }

        // Whoever deletes an account stays, so there is always an administrator left to sign in.
        if ($current->getId()->equals($user->getId())) {
            $this->addFlash('danger', 'flash.user.cannotDeleteSelf');

            return $this->redirectToRoute('admin_user_show', ['id' => $user->getId()]);
        }

        // The account is switched off, not removed: the vehicles and the
        // history of this user, and everything they created, refer to it.
        $user->deactivate($current);
        $doctrine->getManager()->flush();

        $this->addFlash('success', 'flash.user.deleted');

        return $this->redirectToRoute('admin_user_index');
    }

    /**
     * Gives a deleted user their account back.
     */
    #[Route('/admin/user/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/restore', methods: ['POST'], name: 'admin_user_restore')]
    #[IsGranted('ROLE_ADMIN')]
    public function restore(Request $request, User $user, ManagerRegistry $doctrine): Response
    {
        $current = $this->getUser();
        if (! $current instanceof User) {
            throw $this->createAccessDeniedException();
        }

        if ($this->isCsrfTokenValid('delete', $request->request->get('token')) && ! $user->isEnabled()) {
            $user->restore($current);
            $doctrine->getManager()->flush();
            $this->addFlash('success', 'flash.user.restored');
        }

        return $this->redirectToRoute('admin_user_index');
    }
}
