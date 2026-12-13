---
title: HelloAsso para Galette
description: Complemento para gestionar el pago de cuotas de membresía y donaciones con HelloAsso
---

> **Nota** — HelloAsso principalmente sirve a **asociaciones y entidades sin
> ánimo de lucro francesas**.

Este complemento proporciona:

* una forma de pago,
* un historial de pagos,
* la creación automática de cotizaciones en Galette una vez validados los pagos.

![Formulario de pago visible por los usuarios *no identificados* en su
cuenta](images/form-public.jpg)

> **Nota** — Este complemento requiere que tu instancia de Galette sea accesible
> públicamente y se sirva con un certificado SSL válido.

## Instalación

En primer lugar, descarga el plugin:

* [Obtener el último plugin
  HelloAsso!](https://github.com/galette-plugins/plugin-helloasso/releases/latest)
* [Obtener la versión nocturna del plugin
  HelloAsso!](https://galette.eu/download/plugins/galette-plugin-helloasso-dev.tar.bz2)

Extraer la carpeta descargada en el directorio `plugins` de Galette. Por
ejemplo, en Linux (reemplazando *{url}* y *{version}* con los valores
correspondientes):

```
$ cd /var/www/html/galette/plugins
$ wget {url}
$ tar xjvf galette-plugin-helloasso-{version}.tar.bz2
```

## Inicialización de la base de datos

Para que funcione, este plugin requiere varias tablas en la base de datos.
Consulta la [interfaz de gestión de plugins de
Galette](https://doc.galette.eu/en/master/plugins/index.html#plugins-managment).

And that's it; the *HelloAsso* plugin is installed. :)

## Uso del plugin

Una vez instalado el plugin, se añade un grupo *Helloasso* al menú de Galette
cuando un usuario está identificado, permitiendo a los administradores y
miembros del personal definir las configuraciones del plugin y ver el historial
de pagos.

![Menú del plugin](images/menu.jpg)

El formulario de pago está disponible desde las páginas públicas de Galette.

Solo los usuarios *identificados* pueden hacer pagos *con extensión de
membresía* (o cuotas de membresía).

![Formulario de pago visible para usuarios identificados](images/form.jpg)

Los visitantes (usuarios *no identificados* en su cuenta) solo pueden realizar
pagos de cotizaciones *sin extensión de membresía* (o donaciones). En este caso,
no se crea automáticamente una cotización en Galette, el pago solo aparece en el
historial de pagos del plugin con el valor "None" en la columna "Membre".

![Historial de pagos](images/history.jpg)

## Preferencias

![Preferencias](images/settings.jpg)

### Ajustes

* **URL de devolución de llamada (callback) para configurar en HelloAsso**:
  introduce esta URL en el campo *"Mon URL de callback"*, en la sección
  "Intégrations et API" de la cuenta de HelloAsso de tu asociación.
* **Habilitar modo de prueba**: para usar el modo de prueba, primero crea una
  cuenta de prueba en
  [helloasso-sandbox.com](https://www.helloasso-sandbox.com). Puedes entonces
  comprobar cómo funciona el plugin sin realizar pagos reales en línea.

  > **Advertencia** — En este modo, nunca utilices números de tarjeta de crédito
  > reales, sino solo tarjetas de prueba (ver la lista de tarjetas de prueba de
  > la [documentación de Stripe](https://docs.stripe.com/testing#cards) o de la
  > [documentación de
  > Worldline](https://docs.sips.worldline-solutions.com/fr/cartes-de-test.html)).

* **Tu organizationSlug**: lo encontrarás en la barra de direcciones de tu
  navegador mientras tengas la sesión iniciada en la cuenta de HelloAsso de tus
  organización. Es la primera parte de la ruta de la URL de tu cuenta. Por
  ejemplo, en la URL `https://admin.helloasso.com/{organizationSlug}/accueil` es
  *{organizationSlug}*.
* **Tu clientId**: lo encontrarás en el campo *"Mon clientID"*, en la sección
  "Intégrations et API" de la cuenta de HelloAsso de tu asociación.
* **Tu clientSecret**: lo encontrarás en el campo *"Mon clientSecret"*, en la
  sección "Intégrations et API" de la cuenta de HelloAsso de tu asociación.

![La sección "Intégrations et API" de la cuenta de
HelloAsso](images/helloasso-account.jpg)

* **Aceptar transferencias SEPA** : por defecto, solo se proponen pagos con
  tarjeta de crédito en el formulario de pago de HelloAsso. Habilita esta opción
  si también quieres proponer en el formulario transferencias SEPA.
* **Tipos de cotizaciones**: en esta tabla, puedes desactivar los [tipos de
  cotización configurados en
  Galette](https://doc.galette.eu/en/master/usermanual/contributions.html#contributions-types)
  que no quieres que se propongan como motivo de pago en el formulario de pago.

  *Los tipos de cotización con importe cero, o cuyo importe no esté configurado,
  no se ofrecerán como motivos de pago en el formulario, incluso si no están
  marcados como inactivos en la tabla.*

  > **Nota** — Se puede definir una descripción, que se mostrará debajo de cada
  > motivo de pago propuesto en el formulario de pago, desde la [configuración
  > de los tipos de
  > cotización](https://doc.galette.eu/en/master/usermanual/contributions.html#contributions-types)
  > de Galette.

> **Nota** — Es posible decidir quién puede acceder al formulario de pago en los
> parámetros de visibilidad de las páginas públicas de Galette. Elija la opción
> deseada en los [parámetros de visibilidad de las páginas
> públicas](https://doc.galette.eu/en/master/usermanual/preferences.html#parameters).

### Estado de la conexión

Esta pantalla muestra si el complemento está configurado correctamente y
conectado a HelloAsso.

![Estado de la conexión de HelloAsso](images/status.jpg)
