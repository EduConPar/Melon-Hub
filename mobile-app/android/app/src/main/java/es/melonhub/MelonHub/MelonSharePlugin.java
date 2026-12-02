package es.melonhub.MelonHub;

import android.content.ActivityNotFoundException;
import android.content.ComponentName;
import android.content.ContentResolver;
import android.content.ContentValues;
import android.content.Intent;
import android.net.Uri;
import android.os.Build;
import android.os.Environment;
import android.provider.MediaStore;
import android.util.Base64;
import androidx.core.content.FileProvider;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import java.io.File;
import java.io.FileOutputStream;
import java.io.OutputStream;

/* "Compartir canción" (assets/js/melon-share.js) desde la app (APK 1.11):
   el WebView no tiene navigator.share, así que la web pasa aquí el vídeo
   de la historia (o solo el texto con el enlace):
     Capacitor.nativePromise('MelonShare', 'compartir', {
         data,      // base64 del archivo (opcional: sin él, solo texto)
         mime,      // 'video/mp4', 'image/png'…
         nombre,    // nombre del archivo
         texto,     // texto con el enlace (opcional)
         paquete,   // app a la que va (com.instagram.android, com.whatsapp…); sin él, el menú de Android
         historia   // true: directo al editor de historias de Instagram
     }) → { ok: true } | rechazo 'no-app' si esa app no está instalada.
   El archivo va a la caché (cache-path de file_paths.xml) y se pasa con
   FileProvider; se pisa en cada envío para no llenar la caché.

   guardar (APK 1.12): guarda una imagen en la galería, carpeta
   Pictures/Melon Hub (Descargar del Melon Wrapped; el WebView no descarga
   blobs, así que <a download> no hacía nada):
     Capacitor.nativePromise('MelonShare', 'guardar', { data, mime, nombre })
       → { ok: true } | rechazo 'viejo' en Android < 10 (sin MediaStore con
         carpeta propia haría falta pedir permiso de almacenamiento: la
         web abre entonces el menú de compartir para elegir dónde). */
@CapacitorPlugin(name = "MelonShare")
public class MelonSharePlugin extends Plugin {

    private static final String IG = "com.instagram.android";
    /* Pantalla de Instagram que abre el editor de historias con lo que le
       llega (la que usan las apps que comparten historias sin el SDK de
       Facebook). Si no existe en esa versión, se manda a Instagram sin más. */
    private static final String IG_HISTORIA = "com.instagram.share.handleractivity.StoryShareHandlerActivity";

    @PluginMethod
    public void compartir(PluginCall call) {
        String data = call.getString("data");
        String mime = call.getString("mime", "text/plain");
        String nombre = call.getString("nombre", "melonhub");
        String texto = call.getString("texto");
        String paquete = call.getString("paquete");
        boolean historia = Boolean.TRUE.equals(call.getBoolean("historia", false));

        Intent intent = new Intent(Intent.ACTION_SEND);
        try {
            if (data != null && !data.isEmpty()) {
                File dir = new File(getContext().getCacheDir(), "compartir");
                if (!dir.exists()) dir.mkdirs();
                File[] viejos = dir.listFiles();
                if (viejos != null) for (File f : viejos) f.delete();
                File file = new File(dir, nombre.replaceAll("[^A-Za-z0-9._-]", "_"));
                try (FileOutputStream out = new FileOutputStream(file)) {
                    out.write(Base64.decode(data, Base64.DEFAULT));
                }
                Uri uri = FileProvider.getUriForFile(getContext(), getContext().getPackageName() + ".fileprovider", file);
                intent.setType(mime);
                intent.putExtra(Intent.EXTRA_STREAM, uri);
                intent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
                /* Algunas apps (Instagram) leen el archivo del ClipData. */
                intent.setClipData(android.content.ClipData.newRawUri("", uri));
            } else {
                intent.setType("text/plain");
            }
            if (texto != null && !texto.isEmpty()) intent.putExtra(Intent.EXTRA_TEXT, texto);
        } catch (Exception e) {
            call.reject("No se ha podido preparar el archivo", e);
            return;
        }

        if (paquete == null || paquete.isEmpty()) {
            Intent chooser = Intent.createChooser(intent, "Compartir");
            chooser.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            getActivity().startActivity(chooser);
            call.resolve(ok());
            return;
        }

        if (historia && IG.equals(paquete)) {
            Intent ig = new Intent(intent);
            ig.setComponent(new ComponentName(IG, IG_HISTORIA));
            try {
                getActivity().startActivity(ig);
                call.resolve(ok());
                return;
            } catch (ActivityNotFoundException | SecurityException ignored) { /* a Instagram sin más */ }
        }
        intent.setPackage(paquete);
        try {
            getActivity().startActivity(intent);
            call.resolve(ok());
        } catch (ActivityNotFoundException e) {
            call.reject("no-app");
        }
    }

    @PluginMethod
    public void guardar(PluginCall call) {
        String data = call.getString("data");
        String mime = call.getString("mime", "image/png");
        String nombre = call.getString("nombre", "melonhub.png").replaceAll("[\\/:*?\"<>|]", "_");
        if (data == null || data.isEmpty()) { call.reject("sin datos"); return; }
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q) { call.reject("viejo"); return; }
        ContentResolver cr = getContext().getContentResolver();
        ContentValues v = new ContentValues();
        v.put(MediaStore.Images.Media.DISPLAY_NAME, nombre);
        v.put(MediaStore.Images.Media.MIME_TYPE, mime);
        v.put(MediaStore.Images.Media.RELATIVE_PATH, Environment.DIRECTORY_PICTURES + "/Melon Hub");
        v.put(MediaStore.Images.Media.IS_PENDING, 1);
        Uri uri = null;
        try {
            uri = cr.insert(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, v);
            if (uri == null) throw new Exception("insert");
            try (OutputStream out = cr.openOutputStream(uri)) {
                if (out == null) throw new Exception("stream");
                out.write(Base64.decode(data, Base64.DEFAULT));
            }
            ContentValues listo = new ContentValues();
            listo.put(MediaStore.Images.Media.IS_PENDING, 0);
            cr.update(uri, listo, null, null);
            call.resolve(ok());
        } catch (Exception e) {
            if (uri != null) try { cr.delete(uri, null, null); } catch (Exception ignored) { }
            call.reject("No se ha podido guardar", e);
        }
    }

    private static JSObject ok() {
        JSObject r = new JSObject();
        r.put("ok", true);
        return r;
    }
}
