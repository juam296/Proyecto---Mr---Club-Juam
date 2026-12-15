const listaactividades = document.getElementById("listaActividades");
let esAdministrador = false;
let actividades = [];
let accionesConfiguradas = false;
const formularioActividad = document.getElementById("formActividad");
const modalActividad = new bootstrap.Modal(
    document.getElementById("modalActividad"),
);


async function solicitarApi(metodo, datos) {
    const opciones = {
        method: metodo,
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(datos)
    }

    if (datos) {
        opciones.body = JSON.stringify(datos);
    }
    const respuesta = await fetch("../modelos/gestionarActividades.php", opciones);
    const resultado = await respuesta.json();
    if (respuesta.status === 401) {
        window.location.href = "../Vista/login.html";
    }
    if (!respuesta.ok) {
        throw new Error(resultado.message || resultado.mensaje || "Error en la solicitud");
    }
    return resultado;
}

async function cargarActividades() {
    try {
        const resultado = await solicitarApi("GET");
        esAdministrador = resultado.rol === "admin";
        configurarAcciones(); // Corregido el nombre de la función
        actividades = resultado.actividades;
        mostrarActividades();

    } catch (error) {
        alert("Error al cargar las actividades: " + error.message);
    }

    function mostrarActividades() {
        listaactividades.replaceChildren();
        if (actividades.length === 0) {
            const fila = document.createElement("tr");
            const celda = document.createElement("td");
            celda.colSpan = esAdministrador ? 7 : 6;
            celda.className = "text-center py-4 text-muted";
            celda.textContent = "No hay actividades disponibles.";
            fila.append(celda);
            listaactividades.append(fila);
            return;
        }
        actividades.forEach((actividad) => {
            const fila = document.createElement("tr");
            fila.append(
                crearCelda(actividad.nombreActividad),
                crearCelda(actividad.fechaEvento),
                crearCelda(actividad.municipio),
                crearCelda(actividad.totalRecaudado === null ? "Pendiente" : Number(actividad.totalRecaudado).toLocaleString("es-CO", { style: "currency", currency: "COP" })),
                crearCelda(actividad.cantidadParticipantes ?? 0),
                crearCelda(actividad.estado ?? "Programada"),
            );
            if (!esAdministrador) {
                const participacion = document.createElement("td");
                const botonParticipar = document.createElement("button");
                botonParticipar.type = "button";
                botonParticipar.className = actividad.participa
                    ? "btn btn-sm btn-success"
                    : "btn btn-sm btn-outline-success";
                botonParticipar.textContent = actividad.participa ? "Participando" : "Participar";
                botonParticipar.disabled = actividad.participa || actividad.estado === "Finalizada";
                botonParticipar.addEventListener("click", () => participar(actividad));
                participacion.append(botonParticipar);
                fila.append(participacion);
            }
            if (esAdministrador) {
                const acciones = document.createElement("td");
                acciones.className = "text-nowrap";

                const botonEditar = document.createElement("button");
                botonEditar.type = "button";
                botonEditar.className = "btn btn-sm btn-outline-primary me-2";
                botonEditar.innerHTML = '<i class="bi bi-pencil-square"></i>';
                botonEditar.addEventListener("click", () => abrirEdicion(actividad));

                const botonEliminar = document.createElement("button");
                botonEliminar.type = "button";
                botonEliminar.className = "btn btn-sm btn-outline-danger";
                botonEliminar.innerHTML = '<i class="bi bi-trash"></i>';
                botonEliminar.addEventListener("click", () => eliminarActividad(actividad));

                if (actividad.estado !== "Finalizada") {
                    const botonFinalizar = document.createElement("button");
                    botonFinalizar.type = "button";
                    botonFinalizar.className = "btn btn-sm btn-outline-success ms-2";
                    botonFinalizar.textContent = "Finalizar";
                    botonFinalizar.addEventListener("click", () => finalizarActividad(actividad));
                    acciones.append(botonEditar, botonFinalizar, botonEliminar);
                } else {
                    acciones.append(botonEditar, botonEliminar);
                }

                fila.append(acciones);
            }
            listaactividades.append(fila);
        });
    }
    function crearCelda(texto) {
        const celda = document.createElement("td");
        celda.textContent = texto;
        return celda;
    }
}

async function eliminarActividad(actividad) {
    const confirmar = window.confirm(`¿Desea eliminar la actividad "${actividad.nombreActividad}"?`);

    if (!confirmar) {
        return;
    }

    try {
        await solicitarApi("DELETE", { idActividad: actividad.idActividad });
        await cargarActividades();
        alert("Se elimino Correctamente");
    } catch (error) {
        alert(error.message);
    }
}

async function participar(actividad) {
    try {
        await solicitarApi("POST", {
            accion: "participar",
            idActividad: actividad.idActividad
        });
        await cargarActividades();
        alert("Participación registrada correctamente.");
    } catch (error) {
        alert(error.message);
    }
}

async function finalizarActividad(actividad) {
    const entrada = window.prompt(
        `Ingrese el total recaudado por "${actividad.nombreActividad}"`,
        actividad.totalRecaudado ?? ""
    );
    if (entrada === null || entrada.trim() === "") {
        return;
    }

    const totalRecaudado = Number(entrada);
    if (!Number.isFinite(totalRecaudado) || totalRecaudado < 0) {
        alert("El total recaudado no es válido.");
        return;
    }

    try {
        await solicitarApi("POST", {
            accion: "finalizar",
            idActividad: actividad.idActividad,
            totalRecaudado
        });
        await cargarActividades();
        const fondoClub = totalRecaudado * 0.5;
        alert(`Actividad finalizada. Fondo del club: ${fondoClub.toLocaleString("es-CO", {
            style: "currency",
            currency: "COP"
        })}`);
    } catch (error) {
        alert(error.message);
    }
}

function configurarAcciones() {
    if (accionesConfiguradas) {
        return;
    }
    const botonNueva = document.getElementById("nuevaActividad");
    const encabezadoAcciones = document.getElementById("encabezadoAcciones");

    if (esAdministrador) {
        botonNueva.classList.remove("d-none");
        botonNueva.addEventListener("click", () => nuevaActividad());
        encabezadoAcciones.classList.remove("d-none");
        accionesConfiguradas = true;
        return;
    }
}

function abrirEdicion(actividad) {
    formularioActividad.reset();
    document.getElementById("idActividad").value = actividad.idActividad;
    document.getElementById("nombreActividad").value = actividad.nombreActividad;
    document.getElementById("fechaEvento").value = actividad.fechaEvento;
    document.getElementById("municipio").value = actividad.municipio;
    document.getElementById("totalRecaudado").value =
        actividad.totalRecaudado ?? "";
    document.getElementById("campoTotalRecaudado").classList.remove("d-none");
    document.getElementById("tituloModalActividad").textContent =
        "Editar actividad";
    document.getElementById("guardarActividad").textContent = "Guardar cambios";
    modalActividad.show();
}

function nuevaActividad() {
    formularioActividad.reset();
    document.getElementById("campoTotalRecaudado").classList.add("d-none");
    document.getElementById("tituloModalActividad").textContent =
        "Crear actividad";
    document.getElementById("guardarActividad").textContent = "Guardar actividad";
    modalActividad.show();
}

formularioActividad.addEventListener("submit", async (evento) => {
    evento.preventDefault();
    const idActividad = document.getElementById("idActividad").value;

    const datos = {
        nombreActividad: document.getElementById("nombreActividad").value.trim(),
        fechaEvento: document.getElementById("fechaEvento").value,
        municipio: document.getElementById("municipio").value.trim()
    }
    if (idActividad) {
        datos.idActividad = Number(idActividad);
        const total = document.getElementById("totalRecaudado").value;
        datos.totalRecaudado = total === "" ? null : Number(total);
    }

    try {
        await solicitarApi(idActividad ? "PUT" : "POST", datos);
        modalActividad.hide();
        alert("actualizada correctamente")
        cargarActividades();
    } catch (error) {
        alert(error.message)
    }
});
cargarActividades();