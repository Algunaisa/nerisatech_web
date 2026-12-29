# 🚀 Nerisa Tech

Navegando ideas, creando tecnología.

Bienvenido al repositorio oficial de Nerisa Tech.

Somos una empresa enfocada en el desarrollo de aplicaciones móviles, videojuegos y experiencias digitales. Nuestro objetivo es transformar ideas en productos tecnológicos útiles, accesibles y atractivos para personas y empresas.

---

## 🌊 Nuestra historia

Nerisa Tech nace de la unión de dos nombres:

- Neri
- Isa

Inspirados por la idea de explorar nuevos horizontes, buscamos navegar junto a nuestros clientes desde una idea inicial hasta un producto terminado.

---

## 🎯 Misión

Diseñar y desarrollar aplicaciones móviles y experiencias digitales que permitan a personas y empresas convertir sus ideas en productos tecnológicos accesibles, útiles y atractivos.

---

## 🔭 Visión

Convertirnos en una empresa tecnológica reconocida por la creación de aplicaciones y productos digitales innovadores que generen valor para nuestros clientes y usuarios.

---

## 🛠️ Áreas de trabajo

### 📱 Aplicaciones móviles

- Android
- Aplicaciones de utilidad
- MVPs
- Herramientas para negocios

### 🎮 Videojuegos

- Juegos casuales
- Juegos web
- Prototipos
- Experiencias interactivas

### 💡 Soluciones digitales

- Productos personalizados
- Gamificación
- Experiencias con QR
- Proyectos innovadores

---

## 📂 Estructura del proyecto

/
├── Archivos_web/                  # ÚNICO contenido que se publica
│   ├── index.html
│   ├── ads.txt
│   ├── assets/
│   ├── checador/
│   ├── QRGames/
│   └── isa/
├── Documentacion/
├── nerisatech_landing_propuesta/  # propuesta fuente de la landing
├── server/                        # credenciales y scripts locales (ignorado)
├── deploy.py
└── README.md

---

## 🚧 Estado actual

- [x] Dominio adquirido
- [x] Landing page inicial
- [ ] Logotipo definitivo
- [ ] Primer cliente
- [ ] Portafolio público
- [ ] Aplicación publicada

---

## 🚀 Publicar cambios en nerisatech.com

Todo lo que se publica vive en `Archivos_web/`. El sitio en producción está en Hostinger (FTP), no en GitHub Pages. Las credenciales viven en `server/.env` (ignorado por git).

```bash
python deploy.py compare                        # ver qué difiere entre Archivos_web y el servidor
python deploy.py upload-all                     # subir solo los archivos cambiados
python deploy.py upload index.html ads.txt      # subir archivos concretos (rutas dentro de Archivos_web)
```

- El script nunca borra archivos del servidor.
- La página 404 personalizada vive en `Archivos_web/404.html`. Las rutas inexistentes las atiende la app Node del hosting (`hbuilds/current/nodejs/server.js`), que sirve ese archivo con estatus 404. Si la app se reconstruye desde hbuilds, hay que conservar ese manejador.
- La antigua ruta `/presente/` redirige con 301 a `/checador/`.
- `QRGames/index.html` está protegido: la versión del servidor es más nueva. Sincronízala antes de subirla.
- El subdominio `tools.nerisatech.com` se publica desde el repo `Tools` (`C:\Repo\Tools`).

---

## 🤝 Cómo contribuir

Si formas parte del equipo:

1. Crea una rama nueva.
2. Realiza tus cambios.
3. Haz commit describiendo lo que modificaste.
4. Sube los cambios.
5. Solicita revisión antes de fusionar.

Ejemplo:

git checkout -b nueva-funcionalidad
git add .
git commit -m "Agrega sección de contacto"
git push origin nueva-funcionalidad

---

## 📬 Contacto

📧 hola@nerisatech.com

🌐 https://nerisatech.com

---

## ❤️ Construido por

Neri + Isa

Nerisa Tech

Navegando ideas, creando tecnología.
