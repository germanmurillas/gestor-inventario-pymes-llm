import { usePage } from '@inertiajs/react';
import React, { useState, useRef, useEffect } from 'react';
import { MessageSquare, Send, User, Bot, Search, Plus, Filter, Loader2, ChevronDown } from 'lucide-react';
import axios from 'axios';



// Negritas **así** del modelo se muestran como negrita en lugar de asteriscos.
const conFormato = (texto: string) => texto.split(/(\*\*[^*]+\*\*)/g).map((parte, i) =>
    parte.startsWith('**') && parte.endsWith('**') ? <strong key={i}>{parte.slice(2, -2)}</strong> : <React.Fragment key={i}>{parte}</React.Fragment>);

const FigmaLLM = () => {
    const usuario = (usePage().props as any)?.auth?.user;
    const nombre = (usuario?.name || '').split(' ')[0];
    const saludo = `Hola${nombre ? `, ${nombre}` : ''}. Soy el asistente de inventario de Pymetory. Pregúntame por existencias, lotes, vencimientos o movimientos.`;
    const [sessions, setSessions] = useState<any[]>([]);
    const [activeSessionId, setActiveSessionId] = useState<string | null>(null);
    const [activeSessionTitle, setActiveSessionTitle] = useState<string | null>(null);
    const [messages, setMessages] = useState<any[]>([
        { id: 1, role: 'bot', content: saludo },
    ]);
    const [input, setInput] = useState('');
    const [isThinking, setIsThinking] = useState(false);
    const [searchQuery, setSearchQuery] = useState('');
    const [ragInfo, setRagInfo] = useState<{model:string,source:string,key_name:string}>({model:'—',source:'local',key_name:'Ollama Local'});
    const [selectedModel, setSelectedModel] = useState('gemma3:4b');
    const [selectedSource, setSelectedSource] = useState('local');
    const [dropdownOpen, setDropdownOpen] = useState(false);
    // Modelos agrupados por proveedor (local y los que tienen clave activa), según /api/llm-models.
    type ModeloOpcion = { id: string; detalle: string|null; estado: 'disponible'|'limitado'|'no_disponible'; motivo: string|null; marca: 'respaldo'|'recomendado'|null; destacado?: boolean };
    const [gruposAbiertos, setGruposAbiertos] = useState<Record<string, boolean>>({});
    const [grupos, setGrupos] = useState<{fuente:string,etiqueta:string,descripcion?:string,modelos:ModeloOpcion[]}[]>([]);
    // FIX-UI: true cuando la seleccion NO se pudo persistir => el pill se marca en rojo
    // en vez de mostrar un modelo que el backend no usa.
    const [modelDirty, setModelDirty] = useState(false);
    const [canChangeModel, setCanChangeModel] = useState(true);
    const scrollRef = useRef<HTMLDivElement>(null);

    // FIX-UI: el dropdown solo se cerraba al elegir un modelo; quedaba tapando
    // el texto de la respuesta del chat si el usuario hacía click en otro lado.
    const dropdownRef = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (!dropdownOpen) return;
        const onDocClick = (e: MouseEvent) => {
            if (dropdownRef.current && !dropdownRef.current.contains(e.target as Node)) {
                setDropdownOpen(false);
            }
        };
        const onEsc = (e: KeyboardEvent) => { if (e.key === 'Escape') setDropdownOpen(false); };
        document.addEventListener('mousedown', onDocClick);
        document.addEventListener('keydown', onEsc);
        return () => {
            document.removeEventListener('mousedown', onDocClick);
            document.removeEventListener('keydown', onEsc);
        };
    }, [dropdownOpen]);

    const changeModel = async (source: string, model: string) => {
        const prevSource = selectedSource;
        const prevModel  = selectedModel;
        setSelectedSource(source);
        setSelectedModel(model);
        setDropdownOpen(false);
        try {
            const r = await axios.put('/settings', { settings: { llm_modelo: model, llm_source: source } });
            // FIX-UI: el endpoint puede responder 200 sin haber escrito nada -> verificar
            if (r.data?.success === false) throw new Error(r.data?.message || 'no persistido');
            setModelDirty(false);
        } catch (e: any) {
            // FIX-UI: antes 'catch {}' se comía el 403 (PUT /settings es role:admin)
            // y el pill quedaba mintiendo. Ahora revertimos y avisamos en la UI.
            setSelectedSource(prevSource);
            setSelectedModel(prevModel);
            setModelDirty(true);
            const motivo = e?.response?.status === 403
                ? 'Solo un administrador puede cambiar el modelo LLM.'
                : (e?.response?.data?.message || 'No se pudo guardar la selección.');
            setMessages(prev => [...prev, { id: Date.now() + 2, role: 'bot', content: `> AVISO: ${motivo} El motor sigue usando ${prevSource} · ${prevModel}.` }]);
        }
    };

    // Historial por páginas de 30: se piden más al acercarse al final de la lista (carga progresiva).
    const [paginaSesiones, setPaginaSesiones] = useState(0);
    const [hayMasSesiones, setHayMasSesiones] = useState(false);
    const [cargandoSesiones, setCargandoSesiones] = useState(false);

    const fetchSessions = async (pagina = 0, buscar = searchQuery) => {
        setCargandoSesiones(true);
        try {
            const res = await axios.get('/chat-sessions', { params: { pagina, buscar: buscar || undefined } });
            if (res.data.sessions) {
                setSessions(prev => pagina === 0 ? res.data.sessions : [...prev, ...res.data.sessions]);
                setPaginaSesiones(pagina);
                setHayMasSesiones(!!res.data.hay_mas);
            }
        } catch (err) {
            // Silence fallback
        } finally {
            setCargandoSesiones(false);
        }
    };

    const alDesplazarSesiones = (e: React.UIEvent<HTMLDivElement>) => {
        const el = e.currentTarget;
        if (hayMasSesiones && !cargandoSesiones && el.scrollTop + el.clientHeight >= el.scrollHeight - 120) {
            fetchSessions(paginaSesiones + 1);
        }
    };

    // La búsqueda se hace en el servidor (no solo sobre las sesiones ya cargadas).
    useEffect(() => {
        const t = setTimeout(() => fetchSessions(0, searchQuery), 300);
        return () => clearTimeout(t);
    }, [searchQuery]);

    useEffect(() => {
        axios.get('/api/llm-models').then(r => {
            setGrupos(Array.isArray(r.data.grupos) ? r.data.grupos : []);
            // FIX-UI: antes se pintaba local[0] (p.ej. qwen3:30b) como modelo activo,
            // aunque settings.llm_modelo fuera otro. Ahora sincronizamos con la DB.
            if (r.data.active_source) setSelectedSource(r.data.active_source);
            const activo = r.data.effective_model || r.data.active_model;
            if (activo) setSelectedModel(activo);
            setCanChangeModel(r.data.can_change_model !== false);
        }).catch(() => {});
    }, []);

    const handleSelectSession = async (sessionId: string, sessionTitle: string) => {
        setActiveSessionId(sessionId);
        setActiveSessionTitle(sessionTitle);
        setIsThinking(true);
        try {
            const res = await axios.get(`/chat-sessions/${sessionId}`);
            if (res.data.messages) {
                const loaded: any[] = [];
                res.data.messages.forEach((item: any, idx: number) => {
                    loaded.push({
                        id: idx * 2 + 2,
                        role: 'user',
                        content: item.prompt
                    });
                    loaded.push({
                        id: idx * 2 + 3,
                        role: 'bot',
                        content: item.response
                    });
                });
                setMessages(loaded.length > 0 ? loaded : [
                    { id: 1, role: 'bot', content: saludo },
                ]);
            }
        } catch (err) {
            // Error handling
        } finally {
            setIsThinking(false);
        }
    };

    const handleNewChat = () => {
        setActiveSessionId(null);
        setActiveSessionTitle(null);
        setMessages([
            { id: 1, role: 'bot', content: saludo },
        ]);
        setInput('');
    };

    useEffect(() => {
        if (scrollRef.current) {
            scrollRef.current.scrollTop = scrollRef.current.scrollHeight;
        }
    }, [messages, isThinking]);

    const handleSendMessage = async () => {
        if (!input.trim() || isThinking) return;

        const userMessage = { id: Date.now(), role: 'user', content: input };
        setMessages(prev => [...prev, userMessage]);
        const currentInput = input;
        setInput('');
        setIsThinking(true);

        try {
            const response = await axios.post('/chat-rag', { 
                prompt: currentInput,
                session_id: activeSessionId,
                session_title: activeSessionTitle
            });
            const botMessage = { 
                id: Date.now() + 1, 
                role: 'bot', 
                content: response.data.response || 'El sistema no devolvió una respuesta clara.' 
            };
            setMessages(prev => [...prev, botMessage]);

            setRagInfo({ model: response.data.model || '—', source: response.data.source || 'local', key_name: response.data.key_name || '—' });
            // El selector muestra el modelo configurado; si respondió un respaldo, se ve en la línea de estado (ragInfo).

            if (!activeSessionId && response.data.session_id) {
                setActiveSessionId(response.data.session_id);
                setActiveSessionTitle(response.data.session_title);
                fetchSessions();
            }
        } catch (error: any) {
            const errorMessage = { 
                id: Date.now() + 1, 
                role: 'bot', 
                content: `> ERROR CRITICO: ${error.response?.data?.response || 'Falla en la comunicación con el motor LLM.'}` 
            };
            setMessages(prev => [...prev, errorMessage]);
        } finally {
            setIsThinking(false);
        }
    };

    const filteredSessions = sessions;

    return (
        <div className="flex h-[calc(100dvh-11rem)] lg:h-full gap-8 animate-in fade-in duration-500">
            {/* Chat List Sidebar (Mockup 10 Left) */}
            <aside className="pm-chatlist hidden lg:flex w-80 border-r border-slate-700/30 pr-8 space-y-6 flex-col h-full">
                 <div className="flex items-center justify-between">
                     <h2 className="text-xl font-bold uppercase tracking-tight">Chat Pymetory</h2>
                     <button onClick={handleNewChat} className="p-2 hover:bg-slate-800/30 rounded-lg transition-colors border border-slate-700/30 shadow-sm" title="Nuevo Chat">
                         <Plus size={18} />
                     </button>
                 </div>

                 <div className="relative">
                     <Search size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                     <input 
                        type="text" 
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                        placeholder="Buscar auditoría..." 
                        className="w-full bg-slate-900/80 backdrop-blur-xl border border-slate-700/30 rounded-lg pl-10 pr-4 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-indigo-500"
                     />
                 </div>

                 <div className="space-y-2 flex-1 overflow-y-auto" onScroll={alDesplazarSesiones}>
                     {filteredSessions.map((s) => (
                         <div 
                            key={s.session_id} 
                            onClick={() => handleSelectSession(s.session_id, s.session_title)}
                            className={`p-4 rounded-lg border cursor-pointer transition-all ${
                                activeSessionId === s.session_id 
                                ? 'bg-indigo-500/10 border-indigo-500/25 shadow-sm' 
                                : 'bg-slate-900/80 backdrop-blur-xl border-slate-700/40 hover:border-slate-600'
                            }`}
                         >
                             <div className="text-sm font-bold truncate text-slate-300">{s.session_title || 'Nueva Consulta'}</div>
                             <div className="text-[10px] text-slate-400 uppercase tracking-wider mt-1 truncate">
                                {s.last_activity ? new Date(s.last_activity).toLocaleDateString() : 'Auditoría FEFO'}
                             </div>
                         </div>
                     ))}
                     {cargandoSesiones && <div className="text-center p-2 text-[10px] text-slate-400 uppercase tracking-widest">Cargando…</div>}
                     {!cargandoSesiones && filteredSessions.length === 0 && (
                         <div className="text-center p-4 text-xs font-bold text-slate-400 uppercase tracking-widest">No hay chats previos</div>
                     )}
                 </div>
            </aside>

            {/* Chat Window (Mockup 10 Center) */}
            <div className="flex-1 flex flex-col bg-slate-900/80 backdrop-blur-xl border border-slate-700/30 rounded-xl overflow-hidden shadow-sm">
                <header className="px-6 py-4 border-b border-slate-700/40 flex items-center justify-between bg-slate-800/40 relative z-20">
                    <div className="flex items-center gap-3">
                        <div className="w-8 h-8 bg-indigo-600 rounded flex items-center justify-center text-white">
                            <Bot size={18} />
                        </div>
                        <div>
                            <div className="text-sm font-bold">Motor RAG Pymetory</div>
                            <div className="flex items-center gap-1.5">
                                <span className={`w-1.5 h-1.5 rounded-full ${isThinking ? 'bg-amber-500 animate-pulse' : 'bg-green-500'}`}></span>
                                <span className="text-[10px] font-bold text-slate-400 uppercase tracking-widest">
                                    {isThinking ? 'Procesando RAG...' : 'En línea'}
                                </span>
                                {!isThinking && ragInfo.model !== '—' && (
                                    <span className="text-[09px] font-mono text-slate-400 ml-2 truncate max-w-[280px]" title={`${ragInfo.model} · ${ragInfo.source} · ${ragInfo.key_name}`}>
                                        {ragInfo.model} <span className="text-rose-400">·</span> {ragInfo.source} <span className="text-rose-400">·</span> {ragInfo.key_name}
                                    </span>
                                )}
                            </div>
                        </div>
                        {/* FIX-UI: ref para click-outside (cerrar al pulsar fuera) */}
                        <div className="relative" ref={dropdownRef}>
                            <button
                                onClick={() => canChangeModel && setDropdownOpen(!dropdownOpen)}
                                aria-haspopup="listbox"
                                aria-expanded={dropdownOpen}
                                aria-label={`Modelo activo: ${selectedSource} ${selectedModel}. Cambiar modelo`}
                                title={modelDirty ? 'No se pudo guardar la selección — el motor sigue usando el modelo anterior' : `Modelo persistido en settings: ${selectedModel}`}
                                className={`flex items-center gap-1.5 bg-slate-950 border rounded-md px-2.5 py-1 text-[10px] font-bold text-slate-200 transition-colors ${modelDirty ? 'border-rose-500' : 'border-slate-600 hover:border-slate-400'}`}
                            >
                                <span className="text-rose-400 uppercase tracking-wider">{selectedSource === 'local' ? 'LOCAL' : (grupos.find(g => g.fuente === selectedSource)?.etiqueta || selectedSource).split(' ')[0]}</span>
                                <span className="text-slate-500">·</span>
                                <span className="truncate max-w-[120px]">{selectedModel}</span>
                                {modelDirty && <span className="text-rose-400 font-black" aria-hidden="true">!</span>}
                                <ChevronDown size={12} className={`transition-transform ${dropdownOpen ? 'rotate-180' : ''}`} />
                            </button>
                            {dropdownOpen && (
                                <div
                                    role="listbox"
                                    aria-label="Seleccionar modelo LLM"
                                    className="absolute right-0 top-full mt-2 z-50 bg-slate-950 border border-slate-600 rounded-lg shadow-2xl w-[min(92vw,380px)] max-h-[min(65vh,480px)] overflow-y-auto custom-scrollbar"
                                >
                                    {grupos.map((g, gi) => (
                                        <div key={g.fuente} role="group" aria-labelledby={`grupo-${g.fuente}`}>
                                            <div id={`grupo-${g.fuente}`} className={`sticky top-0 z-10 bg-slate-800/95 backdrop-blur-sm px-3 py-2 border-b border-slate-600 ${gi > 0 ? 'border-t' : ''}`}>
                                                <div className="text-[10px] leading-4 font-black uppercase tracking-widest text-slate-200">{g.etiqueta}</div>
                                                {g.descripcion && <div className="text-[10px] leading-4 text-slate-400 normal-case">{g.descripcion}</div>}
                                            </div>
                                            {g.modelos.length === 0 && <div className="px-3 py-2 text-[11px] text-slate-400">Sin modelos disponibles</div>}
                                            {(() => {
                                                // Con listas largas se muestran primero los destacados (o los 6 primeros) y el resto con "Ver más".
                                                const destacados = g.modelos.filter(m => m.destacado || (selectedSource === g.fuente && selectedModel === m.id));
                                                const base = destacados.length ? destacados : g.modelos.slice(0, 6);
                                                const visibles = gruposAbiertos[g.fuente] || g.modelos.length <= 8 ? g.modelos : base;
                                                const ocultos = g.modelos.length - visibles.length;
                                                return (<>
                                            {visibles.map(m => {
                                                const activo = selectedSource === g.fuente && selectedModel === m.id;
                                                const deshabilitado = m.estado === 'no_disponible';
                                                return (
                                                    <button
                                                        key={`${g.fuente}-${m.id}`}
                                                        role="option"
                                                        aria-selected={activo && !deshabilitado}
                                                        aria-disabled={deshabilitado || undefined}
                                                        onClick={() => { if (!deshabilitado) changeModel(g.fuente, m.id); }}
                                                        className={`w-full text-left px-3 py-2 transition-colors ${deshabilitado ? 'cursor-not-allowed opacity-50' : 'hover:bg-slate-700'} ${activo ? 'bg-slate-700 border-l-2 border-rose-500' : 'border-l-2 border-transparent'}`}
                                                    >
                                                        <span className="flex items-center gap-2">
                                                            <span className={`w-1.5 h-1.5 rounded-full shrink-0 ${deshabilitado ? 'bg-slate-500' : m.estado === 'limitado' ? 'bg-amber-400' : 'bg-emerald-400'}`} aria-hidden="true"></span>
                                                            <span className={`text-[11px] truncate ${deshabilitado ? 'text-slate-400' : 'text-slate-100'} ${activo ? 'font-bold' : ''}`}>{m.id}</span>
                                                            {m.marca && <span className="shrink-0 px-1.5 rounded bg-indigo-500/20 text-indigo-200 text-[9px] font-black uppercase tracking-wider">{m.marca}</span>}
                                                            {m.detalle && <span className="ml-auto shrink-0 font-mono text-[10px] text-slate-400">{m.detalle}</span>}
                                                        </span>
                                                        {m.motivo && <span className={`block pl-3.5 text-[10px] leading-4 ${m.estado === 'limitado' ? 'text-amber-300' : 'text-slate-400'}`}>{m.motivo}</span>}
                                                    </button>
                                                );
                                            })}
                                            {ocultos > 0 && (
                                                <button type="button" onClick={() => setGruposAbiertos(a => ({ ...a, [g.fuente]: true }))}
                                                    className="w-full text-left px-3 py-2 text-[10px] font-bold uppercase tracking-wider text-indigo-300 hover:bg-slate-800">
                                                    Ver {ocultos} más
                                                </button>
                                            )}
                                                </>);
                                            })()}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                </header>

                <div ref={scrollRef} className="flex-1 overflow-auto p-6 space-y-6 scroll-smooth">
                    {messages.map((msg) => (
                        <div key={msg.id} className={`flex ${msg.role === 'user' ? 'justify-end' : 'justify-start'}`}>
                            <div className={`max-w-[80%] p-4 rounded-xl text-sm ${msg.role === 'user' ? 'pm-bubble-user pm-panel2-plain pm-accent-fg shadow-md' : 'pm-bubble-ai pm-panel pm-text pm-border border shadow-sm'}`}>
                                <div className="font-bold text-[10px] mb-1 uppercase tracking-widest pm-text-muted">{msg.role === 'user' ? (nombre || 'Tú') : 'Asistente'}</div>
                                <div className="leading-relaxed whitespace-pre-wrap text-sm">{conFormato(String(msg.content ?? ''))}</div>
                            </div>
                        </div>
                    ))}
                    {isThinking && (
                        <div className="flex justify-start">
                            <div className="bg-slate-800/50 border border-slate-700/40 p-4 rounded-xl flex items-center gap-3">
                                <Loader2 size={16} className="animate-spin text-slate-200" />
                                <span className="text-xs font-bold uppercase tracking-widest opacity-40">Escaneando Lotes...</span>
                            </div>
                        </div>
                    )}
                </div>

                <footer className="p-4 border-t border-slate-700/40 bg-slate-800/40">
                    <div className="relative">
                        <textarea 
                            value={input}
                            onChange={(e) => setInput(e.target.value)}
                            onKeyDown={(e) => e.key === 'Enter' && !e.shiftKey && (e.preventDefault(), handleSendMessage())}
                            placeholder="Ej: ¿Qué lotes vencen esta semana?" 
                            className="w-full bg-slate-900/80 backdrop-blur-xl border border-slate-700/30 rounded-xl pl-4 pr-12 py-3 text-sm focus:outline-none focus:ring-1 focus:ring-indigo-500 min-h-[50px] max-h-[150px] resize-none"
                            rows={1}
                        />
                        <button 
                            disabled={isThinking}
                            onClick={handleSendMessage}
                            aria-label="Enviar pregunta"
                            className="absolute right-3 top-1/2 -translate-y-1/2 bg-indigo-600 text-white p-2 rounded-lg hover:opacity-90 transition-opacity disabled:opacity-20"
                        >
                            <Send size={16} />
                        </button>
                    </div>
                </footer>
            </div>
        </div>
    );
};

export default FigmaLLM;
