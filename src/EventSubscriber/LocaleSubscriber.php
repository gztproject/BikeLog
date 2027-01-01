<?php

// src/EventSubscriber/LocaleSubscriber.php
namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Psr\Log\LoggerInterface;

class LocaleSubscriber implements EventSubscriberInterface {
	/** The language someone chose, or that of their browser. A session ends within the hour, staying signed in lasts a year, and the language has to last as long. */
	public const COOKIE = 'bikelog_locale';

	/** The request attribute with the language to put into the cookie. */
	public const REMEMBER = '_remember_locale';

	private $defaultLocale;
	private $locales;
	private $logger;
	public function __construct(LoggerInterface $logger, $defaultLocale = 'en', string $locales = 'en|sl') {
		$this->logger = $logger;
		$this->locales = array_values ( array_filter ( explode ( '|', trim ( $locales ) ), 'strlen' ) );
		if (empty ( $this->locales )) {
			throw new \UnexpectedValueException ( 'The list of supported locales must not be empty.' );
		}
		if (! \in_array ( $defaultLocale, $this->locales, true )) {
			throw new \UnexpectedValueException ( sprintf ( 'The default locale ("%s") must be one of "%s".', $defaultLocale, $locales ) );
		}
		$this->defaultLocale = $defaultLocale;
	}
	
	public function onKernelRequest(RequestEvent $event): void {
		$request = $event->getRequest ();

		// Symfony's LocaleListener runs after this subscriber and applies the _locale attribute unchecked.
		if ($request->attributes->has ( '_locale' ) && ! $this->isEnabledLocale ( $request->attributes->get ( '_locale' ) )) {
			$request->attributes->remove ( '_locale' );
		}

		// try to see if the locale has been set as a _locale routing parameter
		if ($locale = $this->getRequestedLocale ( $request )) {
			$this->logger->debug("Setting requested locale: ". $locale);
			if ($request->hasSession ()) {
				$request->getSession ()->set ( '_locale', $locale );
			}
			$request->setLocale ( $locale );
			$request->attributes->set ( self::REMEMBER, $locale );
			return;
		}

		$remembered = $request->cookies->all () [self::COOKIE] ?? null;
		if (! $this->isEnabledLocale ( $remembered )) {
			$remembered = null;
		}

		if ($request->hasPreviousSession ()) {
			// if no explicit locale has been set on this request, use one from the session
			$session = $request->getSession ();
			$locale = $session->get ( '_locale', $remembered ?? $this->defaultLocale );
			if (! $this->isEnabledLocale ( $locale )) {
				$session->remove ( '_locale' );
				$locale = $remembered ?? $this->defaultLocale;
			}
			$request->setLocale ( $locale );
			$this->logger->debug("Settting default locale: ". $this->defaultLocale);
			return;
		}

		if ($remembered !== null) {
			$request->setLocale ( $remembered );
			// Counts the year anew, as the cookie that keeps one signed in does.
			$request->attributes->set ( self::REMEMBER, $remembered );
			return;
		}

		$request->setLocale ( $this->defaultLocale );
		$this->logger->debug("No existing session locale found, using the default locale.");
	}

	public function onKernelResponse(ResponseEvent $event): void {
		$locale = $event->getRequest ()->attributes->get ( self::REMEMBER );
		if (! $event->isMainRequest () || $locale === null) {
			return;
		}

		$event->getResponse ()->headers->setCookie ( Cookie::create ( self::COOKIE, $locale, '+1 year' )->withSecure ( $event->getRequest ()->isSecure () ) );
	}

	public static function getSubscribedEvents(): array {
		return [ 
				// must be registered before (i.e. with a higher priority than) the default Locale listener
				KernelEvents::REQUEST => [ 
						[ 
								'onKernelRequest',
								20
						]
				],
				KernelEvents::RESPONSE => 'onKernelResponse'
		];
	}

	private function getRequestedLocale(Request $request): ?string
	{
		$locale = $request->attributes->get ( '_locale' )
			?? $request->query->all ()['_locale']
			?? $request->request->all ()['_locale']
			?? null;

		return $this->isEnabledLocale ( $locale ) ? $locale : null;
	}

	private function isEnabledLocale($locale): bool
	{
		return \is_string ( $locale ) && \in_array ( $locale, $this->locales, true );
	}
}
