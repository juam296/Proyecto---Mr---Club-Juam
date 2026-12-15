const listaPrestamos = document.getElementById("listaPrestamos");
const listaPagos = document.getElementById("listaPagos");
const formularioPago = document.getElementById("formPago");
const selectorPrestamo = document.getElementById("idPrestamoPago");
const campoValorCuota = document.getElementById("valorCuota");
const campoFechaPago = document.getElementById("fechaPago");
const botonGuardarPago = document.getElementById("guardarPago");
const mensajePago = document.getElementById("mensajePago");

let prestamos = [];
let pagos = [];
let rol = "";

async function solicitarApi(metodo, datos = null) {
    const opciones = {
        method: metodo,
        headers: { "Content-Type": "application/json" }
    };
    if (datos) {
        opciones.body = JSON.stringify(datos);
    }

    const respuesta = await fetch("../modelos/pagos.php", opciones);
    let resultado;
    try {
        resultado = await respuesta.json();
    } catch {
        throw new Error("La respuesta del servidor no es válida.");
    }

    if (respuesta.status === 401) {
        window.location.href = "../vista/login.html";
        return null;
    }
    if (!respuesta.ok) {
        throw new Error(resultado.message || resultado.mensaje || "Error en la solicitud.");
    }
    return resultado;
}

function crearCelda(texto) {
    const celda = document.createElement("td");
    celda.textContent = texto ?? "";
    return celda;
}

function formatearValor(valor) {
    return Number(valor || 0).toLocaleString("es-CO", {
        style: "currency",
        currency: "COP"
    });
}

function fechaLocal() {
    const fecha = new Date();
    fecha.setMinutes(fecha.getMinutes() - fecha.getTimezoneOffset());
    return fecha.toISOString().slice(0, 10);
}

async function cargarDatos() {
    try {
        const resultado = await solicitarApi("GET");
        if (!resultado) {
            return;
        }
        prestamos = resultado.prestamos || [];
        pagos = resultado.pagos || [];
        rol = resultado.rol;
        const esAdministrador = rol === "admin";
        document.getElementById("tituloFormularioPago").textContent = esAdministrador
            ? "Consultar pagos"
            : "Registrar pago";
        document.getElementById("camposRegistroPago").classList.toggle("d-none", esAdministrador);
        document.getElementById("ayudaPrestamoPago").textContent = esAdministrador
            ? "Seleccione un préstamo para consultar sus pagos registrados."
            : "Se registra la cuota mensual exacta del préstamo aprobado.";
        document.querySelectorAll("#camposRegistroPago input, #camposRegistroPago button").forEach((campo) => {
            campo.disabled = esAdministrador;
            campo.required = !esAdministrador && campo.id !== "guardarPago";
        });
        selectorPrestamo.setAttribute(
            "aria-label",
            esAdministrador ? "Seleccionar préstamo para consultar pagos" : "Seleccionar préstamo para pagar"
        );
        mostrarPrestamos();
        mostrarPagos();
        cargarSelectorPrestamos();
        actualizarResumenPago();
    } catch (error) {
        listaPrestamos.replaceChildren();
        const fila = document.createElement("tr");
        const celda = crearCelda(error.message);
        celda.colSpan = 8;
        celda.className = "text-center py-4 text-danger";
        fila.append(celda);
        listaPrestamos.append(fila);
        listaPagos.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-danger">No se pudo cargar el historial.</td></tr>';
    }
}

function mostrarPrestamos() {
    listaPrestamos.replaceChildren();
    if (prestamos.length === 0) {
        const fila = document.createElement("tr");
        const celda = crearCelda("No hay préstamos registrados.");
        celda.colSpan = 8;
        celda.className = "text-center py-4 text-muted";
        fila.append(celda);
        listaPrestamos.append(fila);
        return;
    }

    prestamos.forEach((prestamo) => {
        const fila = document.createElement("tr");
        fila.append(
            crearCelda(`#${prestamo.idPrestamo}`),
            crearCelda(prestamo.asociado || "Yo"),
            crearCelda(formatearValor(prestamo.valorPrestamo)),
            crearCelda(prestamo.numeroCuotas),
            crearCelda(prestamo.fechaPrestamo),
            crearCelda(prestamo.estado),
            crearCelda(prestamo.valorCuota === null ? "-" : formatearValor(prestamo.valorCuota)),
            crearCelda(formatearValor(prestamo.saldoPendiente))
        );
        listaPrestamos.append(fila);
    });
}

function mostrarPagos() {
    listaPagos.replaceChildren();
    const pagosVisibles = rol === "admin" && selectorPrestamo.value
        ? pagos.filter((pago) => String(pago.idPrestamo) === selectorPrestamo.value)
        : rol === "admin"
            ? []
            : pagos;
    if (pagosVisibles.length === 0) {
        const fila = document.createElement("tr");
        const mensaje = rol === "admin" && !selectorPrestamo.value
            ? "Seleccione un préstamo para consultar sus pagos."
            : "No hay pagos registrados para este préstamo.";
        const celda = crearCelda(mensaje);
        celda.colSpan = 5;
        celda.className = "text-center py-4 text-muted";
        fila.append(celda);
        listaPagos.append(fila);
        return;
    }

    pagosVisibles.forEach((pago) => {
        const fila = document.createElement("tr");
        fila.append(
            crearCelda(`#${pago.idPago}`),
            crearCelda(`#${pago.idPrestamo}`),
            crearCelda(pago.asociado || "Yo"),
            crearCelda(formatearValor(pago.valorCuota)),
            crearCelda(pago.fechaPago)
        );
        listaPagos.append(fila);
    });
}

function cargarSelectorPrestamos() {
    selectorPrestamo.replaceChildren();
    const opcionInicial = document.createElement("option");
    opcionInicial.value = "";
    opcionInicial.textContent = "Seleccione un préstamo...";
    selectorPrestamo.append(opcionInicial);

    prestamos
        .filter((prestamo) => rol === "admin" ||
            (["Aprobado", "En mora"].includes(prestamo.estado) &&
                prestamo.numeroCuota !== null &&
                Number(prestamo.saldoPendiente) > 0))
        .forEach((prestamo) => {
            const opcion = document.createElement("option");
            opcion.value = prestamo.idPrestamo;
            opcion.textContent = rol === "admin"
                ? `#${prestamo.idPrestamo} - ${prestamo.asociado} - ${prestamo.estado}`
                : `#${prestamo.idPrestamo} - ${formatearValor(prestamo.valorPrestamo)} (${prestamo.numeroCuota}/${prestamo.numeroCuotas} cuotas)`;
            selectorPrestamo.append(opcion);
        });

        if (rol !== "admin" && selectorPrestamo.options.length === 1) {
        const opcion = selectorPrestamo.options[0];
        opcion.textContent = "No hay préstamos aprobados con cuotas pendientes";
    }
}

function actualizarResumenPago() {
    const prestamo = prestamos.find(
        (item) => String(item.idPrestamo) === selectorPrestamo.value
    );
    document.getElementById("montoPrestamo").textContent =
        formatearValor(prestamo?.valorPrestamo);
    document.getElementById("totalAbonado").textContent =
        formatearValor(prestamo?.totalPagado);
    document.getElementById("proximaCuota").textContent =
        formatearValor(prestamo?.valorCuota);
    document.getElementById("numeroCuota").textContent = prestamo
        ? `${prestamo.numeroCuota} de ${prestamo.numeroCuotas}`
        : "-";
    document.getElementById("saldoPendiente").textContent =
        formatearValor(prestamo?.saldoPendiente);

    campoValorCuota.value = prestamo?.valorCuota ?? "";
    const hoy = fechaLocal();
    campoFechaPago.min = prestamo?.siguientePago ?? hoy;
    campoFechaPago.value = prestamo?.siguientePago > hoy
        ? prestamo.siguientePago
        : hoy;
    botonGuardarPago.disabled = !prestamo;
    mensajePago.textContent = prestamo
        ? `Cuota ${prestamo.numeroCuota} vence a partir del ${prestamo.siguientePago}.`
        : "";
    mensajePago.className = "small mb-3 text-muted";
}

selectorPrestamo.addEventListener("change", () => {
    actualizarResumenPago();
    mostrarPagos();
});

formularioPago.addEventListener("submit", async (evento) => {
    evento.preventDefault();
    if (rol === "admin") {
        return;
    }
    const prestamo = prestamos.find(
        (item) => String(item.idPrestamo) === selectorPrestamo.value
    );
    if (!prestamo) {
        return;
    }

    botonGuardarPago.disabled = true;
    mensajePago.textContent = "Guardando pago...";
    mensajePago.className = "small mb-3 text-muted";
    try {
        await solicitarApi("POST", {
            idPrestamo: Number(prestamo.idPrestamo),
            valorCuota: Number(prestamo.valorCuota),
            fechaPago: campoFechaPago.value
        });
        await cargarDatos();
        selectorPrestamo.value = "";
        actualizarResumenPago();
        mensajePago.textContent = "Pago registrado correctamente.";
        mensajePago.className = "small mb-3 text-success";
    } catch (error) {
        mensajePago.textContent = error.message;
        mensajePago.className = "small mb-3 text-danger";
        botonGuardarPago.disabled = false;
    }
});

cargarDatos();
