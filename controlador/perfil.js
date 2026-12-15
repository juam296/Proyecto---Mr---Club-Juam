const formPerfil = document.getElementById("formPerfil");
const camposPerfil = document.getElementById("camposPerfil");
const botonGuardar = document.getElementById("guardarPerfil");
const mensajePerfil = document.getElementById("mensajePerfil");

function mostrarMensajePerfil(texto, tipo = "") {
    mensajePerfil.textContent = texto;
    mensajePerfil.className = `perfil-mensaje ${tipo}`.trim();
}

async function solicitarPerfil(metodo, datos) {
    const opciones = { method: metodo };
    if (datos) {
        opciones.headers = { "Content-Type": "application/json" };
        opciones.body = JSON.stringify(datos);
    }

    const respuesta = await fetch("../modelos/perfil.php", opciones);
    const resultado = await respuesta.json();

    if (respuesta.status === 401) {
        window.location.href = "login.html";
        throw new Error("Tu sesión ha expirado. Inicia sesión nuevamente.");
    }
    if (!respuesta.ok || !resultado.success) {
        throw new Error(resultado.message || "No fue posible guardar los cambios.");
    }
    return resultado;
}

function mostrarDatosPerfil(perfil) {
    Object.entries(perfil).forEach(([campo, valor]) => {
        const entrada = formPerfil.elements.namedItem(campo);
        if (entrada) {
            entrada.value = valor ?? "";
        }
    });
}

async function cargarPerfil() {
    mostrarMensajePerfil("Cargando perfil...");
    try {
        const resultado = await solicitarPerfil("GET");
        mostrarDatosPerfil(resultado.perfil);
        camposPerfil.disabled = false;
        botonGuardar.disabled = false;
        mostrarMensajePerfil("");
    } catch (error) {
        mostrarMensajePerfil(error.message, "error");
        console.error("Error al cargar el perfil:", error);
    }
}

formPerfil.addEventListener("submit", async (evento) => {
    evento.preventDefault();
    botonGuardar.disabled = true;
    mostrarMensajePerfil("Guardando cambios...");

    const datos = Object.fromEntries(new FormData(formPerfil).entries());
    try {
        const resultado = await solicitarPerfil("PUT", datos);
        mostrarDatosPerfil(resultado.perfil);
        localStorage.setItem("nombre", `${resultado.perfil.nombres} ${resultado.perfil.apellidos}`);
        mostrarMensajePerfil("Cambios guardados correctamente.", "exito");
    } catch (error) {
        mostrarMensajePerfil(error.message, "error");
        console.error("Error al guardar el perfil:", error);
    } finally {
        botonGuardar.disabled = false;
    }
});

cargarPerfil();
